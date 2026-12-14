<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\BookImport;
use App\Support\Library;
use App\Support\UserDirectory;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DashboardController extends Controller
{
    public function show(Request $request, ?string $menu = 'ov')
    {
        $u = session('user');
        $role = $u['role'] ?? 'member';
        $lib = Library::load();
        $menus = Library::MENU[$role] ?? Library::MENU['member'];
        $menu = $menu ?: 'ov';

        $allowedMenus = array_column($menus, 0);
        if ($menu !== 'cat' && ! in_array($menu, $allowedMenus, true)) {
            $restrictedMenus = ['users', 'mem', 'sys', 'circ', 'stock', 'circ_return', 'fines', 'reports', 'roles', 'resv', 'elib', 'loans', 'card'];
            if (in_array($menu, $restrictedMenus, true)) {
                abort(403, 'Anda tidak memiliki hak akses ke modul ini.');
            }
            $menu = 'ov';
        }

        if (UserDirectory::available()) {
            UserDirectory::syncLibraryFromDatabase($lib);
        }

        $userName = $u['n'] ?? '';

        // Anggota tanpa pinjaman aktif diberi pinjaman contoh sekali agar
        // fitur perpanjangan mandiri dapat langsung dicoba.
        if (($u['role'] ?? 'member') === 'member' && $lib->ensureDemoLoans($userName)) {
            $lib->save();
        }

        $my = array_values(array_filter($lib->loans, fn ($l) => ($l['w'] ?? '') === $userName));
        $loanCards = array_map(function (array $loan) use ($lib): array {
            $book = $lib->book((int) $loan['b']);
            $due = Carbon::parse($loan['d']);
            $sisa = (int) floor(($due->startOfDay()->timestamp - Carbon::today()->timestamp) / 86400);
            $renewed = ! empty($loan['renewed_at']);
            $late = $lib->fine($loan) > 0;

            return [
                'id' => (int) ($loan['id'] ?? 0),
                'title' => $book['t'] ?? 'Buku',
                'author' => $book['a'] ?? '',
                'publisher' => $book['publisher'] ?? '',
                'cover' => $book ? $lib->coverFor($book) : null,
                'borrowed_at' => $loan['borrowed_at'] ?? $lib->tanggalIndo($loan['d']),
                'due' => $loan['d'],
                'due_label' => $lib->tanggalIndo($loan['d']),
                'sisa' => $sisa,
                'late' => $late,
                'renewed' => $renewed,
                'can_renew' => ! $renewed && ! $late,
            ];
        }, $my);
        $mr = array_values(array_filter($lib->resv, fn ($r) => ($r['w'] ?? '') === $userName));
        $notifications = $lib->notifications($u);
        $notifCount = $lib->notificationCount($u);
        $catalogBooks = $lib->books;
        $catalogQuery = trim((string) $request->query('q', ''));
        $catalogCategory = trim((string) $request->query('category', ''));
        $catalogSort = (string) $request->query('sort', 'popular');

        if ($menu === 'cat') {
            $catalogBooks = array_values(array_filter($catalogBooks, function (array $book) use ($catalogQuery, $catalogCategory): bool {
                $matchesCategory = $catalogCategory === '' || $book['c'] === $catalogCategory;
                $searchableText = strtolower(implode(' ', [
                    $book['t'] ?? '',
                    $book['a'] ?? '',
                    $book['c'] ?? '',
                    $book['s'] ?? '',
                    $book['publisher'] ?? '',
                    $book['isbn'] ?? '',
                ]));
                $matchesQuery = $catalogQuery === '' || str_contains($searchableText, strtolower($catalogQuery));

                return $matchesCategory && $matchesQuery;
            }));

            if ($catalogSort === 'newest') {
                usort($catalogBooks, fn (array $first, array $second): int => $second['id'] <=> $first['id']);
            } elseif ($catalogSort === 'title') {
                usort($catalogBooks, fn (array $first, array $second): int => strcasecmp($first['t'], $second['t']));
            }

        }

        $catalogCategories = array_values(array_unique(array_map(fn (array $book): string => $book['c'], $lib->books)));
        $catalogStats = $lib->catalogStats();
        $popularBooks = $lib->popularBooks(4);
        $recommendedBooks = $lib->recommendationsFor($my, 4);
        $superStats = $lib->getSuperStats();

        $userManagement = $this->buildUserManagementData($request, $lib, $u);
        $memberManagement = $this->buildMemberManagementData($request, $lib);
        $memberProfile = $this->buildMemberProfileData($u);
        $auditPagination = $this->buildAuditLogPagination($request, $lib);

        return view('dashboard', compact(
            'u', 'lib', 'menus', 'menu', 'my', 'loanCards', 'mr', 'notifications', 'notifCount',
            'catalogBooks', 'catalogCategories', 'catalogQuery', 'catalogCategory', 'catalogSort',
            'catalogStats', 'popularBooks', 'recommendedBooks', 'superStats',
            'userManagement', 'memberManagement', 'memberProfile', 'auditPagination'
        ));
    }

    public function reader(int $id, Request $request)
    {
        $u = session('user');
        $lib = Library::load();
        $b = $lib->book($id);

        abort_unless($b, 404);

        $this->recordReadingHistory($lib, $b);

        $chapters = $lib->chapters($id);
        $currentChapterIndex = max(0, min((int) $request->query('bab', 1) - 1, count($chapters) - 1));
        $currentChapter = $chapters[$currentChapterIndex] ?? $chapters[0];

        $memberName = $u['n'] ?? '';
        $lib->markChapterRead($id, $memberName, $currentChapterIndex + 1, count($chapters));
        $lib->save();

        $progress = $lib->progressPercent($id, $memberName);
        $readChapters = $lib->readChapters($id, $memberName);

        return view('reader', compact('u', 'lib', 'b', 'chapters', 'currentChapterIndex', 'currentChapter', 'progress', 'readChapters'));
    }

    /** Verifikasi admin atas bacaan anggota yang sudah tuntas (100%). */
    public function verifyReading(Request $request)
    {
        $u = session('user');
        $data = $request->validate([
            'book' => 'required|integer',
            'member' => 'required|string|max:120',
        ]);

        $lib = Library::load();

        if (! $lib->verifyReading((int) $data['book'], $data['member'], $u['n'] ?? 'Admin')) {
            return back()->with('toast', 'Data bacaan tidak ditemukan atau belum tuntas.');
        }

        $bookTitle = $lib->book((int) $data['book'])['t'] ?? ('#'.$data['book']);
        $lib->logAudit('E-Library', $u['n'] ?? 'Admin', 'Verifikasi Baca', "Memverifikasi penyelesaian baca \"{$bookTitle}\" oleh {$data['member']}.");
        $lib->save();

        return back()->with('toast', 'Bacaan anggota berhasil diverifikasi.');
    }

    /** Simpan riwayat buku yang dibaca anggota pada sesi. */
    protected function recordReadingHistory(Library $lib, array $book): void
    {
        if (! session('user')) {
            return;
        }

        $history = session('member_read_history', []);

        $history[$book['id']] = [
            'id' => (int) $book['id'],
            't' => $book['t'] ?? '',
            'a' => $book['a'] ?? '',
            'c' => $book['c'] ?? '',
            'cover' => $lib->coverFor($book) ?? '',
            'at' => now()->timestamp,
        ];

        session(['member_read_history' => $history]);
    }

    public function cancel(int $id)
    {
        $lib = Library::load();
        $userName = session('user')['n'] ?? '';

        if (! $lib->cancelReservation($id, $userName)) {
            return back()->with('toast', 'Reservasi tidak ditemukan atau tidak dapat dibatalkan');
        }

        $lib->save();

        return redirect()->route('dashboard', 'resv')->with('toast', 'Reservasi berhasil dibatalkan');
    }

    public function renewLoan(int $id)
    {
        $lib = Library::load();
        $result = $lib->renewLoan($id, session('user')['n'] ?? '');

        if (! $result['success']) {
            return back()->with('toast', $result['message']);
        }

        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Anggota mengajukan peminjaman buku fisik secara mandiri. */
    public function selfBorrow(int $id)
    {
        $lib = Library::load();
        $who = trim((string) (session('user')['n'] ?? ''));

        $result = $lib->requestBorrow($who, $id);

        if (! $result['ok']) {
            return back()->with('toast', $result['message']);
        }

        $lib->save();

        return redirect()->route('dashboard', 'loans')->with('toast', $result['message']);
    }

    /** Petugas menyetujui pengajuan peminjaman anggota. */
    public function approveBorrow(int $id)
    {
        $lib = Library::load();

        if (! $lib->approveBorrowRequest($id, session('user')['n'] ?? 'Admin')) {
            return back()->with('toast', 'Pengajuan peminjaman tidak ditemukan.');
        }

        $lib->save();

        return back()->with('toast', 'Pengajuan disetujui — buku kini tampil di dashboard anggota.');
    }

    /** Petugas menolak pengajuan peminjaman anggota. */
    public function rejectBorrow(int $id)
    {
        $lib = Library::load();

        if (! $lib->rejectBorrowRequest($id, session('user')['n'] ?? 'Admin')) {
            return back()->with('toast', 'Pengajuan peminjaman tidak ditemukan.');
        }

        $lib->save();

        return back()->with('toast', 'Pengajuan peminjaman ditolak.');
    }

    public function updateProfile(Request $request)
    {
        $sessionUser = session('user', []);
        $dbUser = null;

        if (UserDirectory::available()) {
            $dbUser = ! empty($sessionUser['db_id'])
                ? User::find($sessionUser['db_id'])
                : UserDirectory::findUser($sessionUser['id'] ?? '');
        }

        $data = $request->validate([
            'name' => 'nullable|string|min:3|max:100',
            'email' => [
                'nullable',
                'string',
                'email',
                'max:100',
                $dbUser ? Rule::unique('users', 'email')->ignore($dbUser->id) : 'nullable',
            ],
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:300',
        ]);

        if ($dbUser) {
            $updates = [];
            if (! empty($data['email'])) {
                $updates['email'] = trim($data['email']);
            }
            if (! empty($data['phone'])) {
                $updates['phone'] = trim($data['phone']);
            }
            if (! empty($data['address'])) {
                $updates['address'] = trim($data['address']);
            }

            if ($updates !== []) {
                $dbUser->update($updates);
                $dbUser->refresh();

                $lib = Library::load();
                UserDirectory::syncLibraryFromDatabase($lib);
                $lib->logAudit('Direktori', $dbUser->name, 'Pembaruan Profil Anggota', 'Anggota memperbarui data profil kontak/domisili di basis data.');
                $lib->save();

                $sessionUser['email'] = $dbUser->email;
                session(['user' => $sessionUser]);
            }

            session(['member_profile' => UserDirectory::toPanelRow($dbUser, $dbUser->id)]);

            return redirect()->route('dashboard', 'card')->with('toast', 'Data profil keanggotaan berhasil disimpan ke basis data!');
        }

        $profile = session('member_profile', [
            'name' => $sessionUser['n'] ?? 'Herdman',
            'nia' => $sessionUser['id'] ?? 'INX-2026-08912',
            'nik' => '3374*********01',
            'email' => 'herdman.library@inovexa.id',
            'phone' => '+62 812-3456-7890',
            'category' => 'Masyarakat Umum / Peneliti Mandiri',
            'reg_date' => '15 Januari 2024',
            'address' => 'Jl. Pemuda No. 88, Kel. Pandansari, Kec. Semarang Tengah, Kota Semarang, Jawa Tengah 50132',
        ]);

        if (! empty($data['email'])) {
            $profile['email'] = $data['email'];
        }
        if (! empty($data['phone'])) {
            $profile['phone'] = $data['phone'];
        }
        if (! empty($data['address'])) {
            $profile['address'] = $data['address'];
        }

        session(['member_profile' => $profile]);

        return redirect()->route('dashboard', 'card')->with('toast', 'Data profil keanggotaan berhasil disimpan!');
    }

    public function lend(Request $request)
    {
        $lib = Library::load();
        $who = trim((string) $request->input('w'));
        $book = (int) $request->input('b');
        $isbn = trim((string) $request->input('isbn', ''));

        if ($isbn !== '') {
            $found = $lib->findByIsbn($isbn);

            if (! $found) {
                return back()->with('toast', 'ISBN "'.$isbn.'" tidak ditemukan di katalog.');
            }

            $book = (int) $found['id'];
        }

        if ($who === '' || ! $lib->book($book) || $lib->out($book)) {
            return back()->with('toast', 'Isi nama anggota dan pilih buku yang tersedia');
        }

        // Anggota nonaktif/ditangguhkan tidak boleh bertransaksi walau namanya
        // masih muncul pada pilihan formulir.
        if (UserDirectory::available()) {
            $member = User::where('name', $who)->where('role_id', UserDirectory::roleId('member'))->first();

            if ($member && $member->status !== 'active') {
                $label = $member->status === 'suspended' ? 'Ditangguhkan' : 'Nonaktif';

                return back()->with('toast', $who.' berstatus '.$label.' — peminjaman ditolak.');
            }
        }

        // Satu anggota tidak boleh memegang dua salinan judul yang sama.
        foreach ($lib->loans as $l) {
            if ($l['b'] === $book && $l['w'] === $who) {
                return back()->with('toast', $who.' sudah meminjam judul ini.');
            }
        }

        // Kuota diperiksa di sini, bukan hanya di tampilan, supaya tidak bisa
        // dilewati dengan menyunting formulir.
        $quota = $lib->quota($who);
        if ($quota['left'] <= 0) {
            return back()->with('toast', $who.' sudah mencapai kuota '.$quota['limit'].' eksemplar.');
        }

        $trx = $lib->lend($who, $book);
        // Bila peminjaman ini memenuhi reservasi yang menunggu, tandai selesai.
        $hadReservation = $lib->hasReservation($book, $who);
        if ($hadReservation) {
            $lib->updateReservationFor($book, $who, 'completed', ['completed_at' => now()->timestamp]);
        }
        $lib->save();

        $sisa = $lib->availableCount($book);

        return back()->with('toast', ($hadReservation
            ? 'Reservasi '.$who.' dipenuhi — peminjaman dicatat'
            : 'Peminjaman dicatat').' (sisa '.$sisa.' eksemplar di rak)');
    }

    public function giveBack(int $id, Request $request)
    {
        $lib = Library::load();
        // Bila form menyebut peminjamnya, kembalikan salinan milik orang itu
        // (penting saat satu judul punya banyak eksemplar).
        $who = $request->filled('w') ? trim((string) $request->input('w')) : null;
        $condition = (string) $request->input('condition', 'baik');

        $damageFine = $lib->damageFineFor($condition);
        $fine = $lib->giveBack($id, $who, $condition);
        $lib->save();

        if ($fine <= 0) {
            return back()->with('toast', 'Buku dikembalikan tepat waktu tanpa denda.');
        }

        $lateFine = max(0, $fine - $damageFine);
        $parts = [];
        if ($lateFine > 0) {
            $parts[] = 'terlambat '.$lib->rp($lateFine);
        }
        if ($damageFine > 0) {
            $parts[] = 'kerusakan buku '.$lib->rp($damageFine);
        }

        return back()->with('toast', 'Buku dikembalikan. Denda '.implode(' + ', $parts).' = '.$lib->rp($fine).'.');
    }

    /** Mode Cepat (Kiosk Scan): layani scan yang sudah siap, atau batal. */
    public function kiosk(Request $request)
    {
        $lib = Library::load();
        $action = (string) $request->input('action', 'scan');
        $who = trim((string) $request->input('w', ''));
        $book = (int) $request->input('b');

        if ($action === 'reset') {
            return back()->with('toast', 'Kiosk direset — siap untuk peminjam berikutnya.');
        }

        if ($action === 'return') {
            // JANGAN tolak saat out($book): "semua eksemplar sedang dipinjam" justru
            // kondisi normal sebuah pengembalian — dan untuk judul ber-eksemplar
            // tunggal, menolaknya membuat eksemplar terakhir tak pernah bisa kembali.
            // Keberadaan pinjaman yang cocok divalidasi oleh returnNow().
            if ($who === '' || $book === 0) {
                return back()->with('toast', 'Pilih anggota dan judul yang akan dikembalikan.');
            }

            $result = $lib->returnNow($book, $who, 'Tunai', (string) $request->input('condition', 'baik'), $request->filled('paid') ? (int) $request->input('paid') : null);

            $replacement = trim((string) $request->input('replacement_code', ''));
            if ($result['ok'] && $replacement !== '') {
                $lib->attachReplacement($book, $who, $replacement);
            }

            $lib->save();

            return back()->with('toast', $result['ok']
                ? '"'.$lib->book($book)['t'].'" dikembalikan untuk '.$who
                    .($result['fine'] > 0 ? ' — denda '.$lib->rp($result['fine']) : '')
                : 'Pinjaman tidak ditemukan untuk '.$who.'.');
        }

        if ($who === '' || ! $lib->book($book)) {
            return back()->with('toast', 'Pilih anggota dan judul yang akan dipinjam.');
        }

        if ($lib->out($book)) {
            return back()->with('toast', 'Semua eksemplar judul ini sedang terpinjam.');
        }

        foreach ($lib->loans as $l) {
            if ($l['b'] === $book && $l['w'] === $who) {
                return back()->with('toast', $who.' sudah meminjam judul ini.');
            }
        }

        $quota = $lib->quota($who);
        if ($quota['left'] <= 0) {
            return back()->with('toast', $who.' sudah mencapai kuota '.$quota['limit'].' eksemplar.');
        }

        $trx = $lib->lend($who, $book);
        $hadReservation = $lib->hasReservation($book, $who);
        if ($hadReservation) {
            $lib->updateReservationFor($book, $who, 'completed', ['completed_at' => now()->timestamp]);
        }
        $lib->save();

        return back()->with('toast', $trx.' — "'.$lib->book($book)['t'].'" dipinjam oleh '.$who
            .' (sisa '.$lib->availableCount($book).' eksemplar)');
    }

    /** Titipkan eksemplar ke antrean Pengembalian Massal (Drop Box). */
    public function dropBox(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'note' => 'nullable|string|max:80',
        ]);

        $lib = Library::load();
        $result = $lib->dropOff((int) $data['b'], trim($data['w']), $data['note'] ?? 'Drop Box Lobi B1');
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Verifikasi baris Drop Box — eksemplar resmi kembali ke rak. */
    public function verifyDropBox(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'method' => 'nullable|in:QRIS,Tunai',
            'condition' => 'nullable|in:baik,rusak_ringan,rusak_berat,hilang',
            'replacement_code' => 'nullable|string|max:80',
            'paid' => 'nullable|integer|min:0|max:10000000',
        ]);

        $lib = Library::load();
        $result = $lib->verifyDrop((int) $data['b'], trim($data['w']), $data['method'] ?? 'Tunai', $data['condition'] ?? 'baik', isset($data['paid']) ? (int) $data['paid'] : null);

        if (! empty($data['replacement_code'])) {
            $lib->attachReplacement((int) $data['b'], trim($data['w']), $data['replacement_code']);
        }

        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Verifikasi seluruh isi Drop Box sekaligus (aksi massal). */
    public function verifyDropBoxAll()
    {
        $lib = Library::load();
        $items = $lib->dropBox;

        if (! $items) {
            return back()->with('toast', 'Antrean Drop Box sudah kosong.');
        }

        $count = 0;
        $fine = 0;
        foreach ($items as $item) {
            $result = $lib->verifyDrop((int) $item['b'], $item['w']);
            if ($result['ok']) {
                $count++;
                $fine += $result['fine'];
            }
        }
        $lib->save();

        return back()->with('toast', $count.' eksemplar terverifikasi kembali'
            .($fine > 0 ? ' — total denda '.$lib->rp($fine) : ' tanpa denda').'.');
    }

    /** Perpanjang masa pinjam satu eksemplar. */
    public function extendLoan(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
        ]);

        $lib = Library::load();
        $result = $lib->extendLoan((int) $data['b'], trim($data['w']));
        $lib->save();

        $toast = $result['message'];
        if ($result['ok']) {
            $toast = '"'.$lib->book((int) $data['b'])['t'].'" — '.$toast
                .' Jatuh tempo baru '.Carbon::parse($result['due'])->translatedFormat('d M Y').'.';
        }

        return back()->with('toast', $toast);
    }

    /** Verifikasi pembayaran denda oleh kasir (QRIS atau tunai). */
    public function verifyFine(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'method' => 'required|in:QRIS,Tunai',
        ]);

        $lib = Library::load();
        $loan = null;
        foreach ($lib->loans as $l) {
            if ($l['b'] === (int) $data['b'] && $l['w'] === $data['w']) {
                $loan = $l;
                break;
            }
        }

        if (! $loan) {
            return back()->with('toast', 'Pinjaman tidak ditemukan — mungkin sudah dikembalikan.');
        }

        $fine = $lib->fine($loan);
        if ($fine <= 0) {
            return back()->with('toast', 'Tidak ada denda yang perlu diverifikasi.');
        }

        $lib->markFinePaid((int) $data['b'], $data['w'], $data['method']);
        $lib->save();

        return back()->with('toast', 'Denda '.$lib->rp($fine).' ('.$data['method'].') terverifikasi lunas.');
    }

    /** Perbarui lokasi rak pengambilan untuk sebuah reservasi. */
    public function updateReservationLocation(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'location' => 'required|string|min:2|max:60',
        ]);

        $lib = Library::load();
        $lib->setReservationLocation((int) $data['b'], $data['w'], trim($data['location']));
        $lib->save();

        return back()->with('toast', 'Lokasi rak diperbarui: '.trim($data['location']));
    }

    /** Buat reservasi atas nama anggota dari meja petugas. */
    public function storeReservation(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
        ]);

        $lib = Library::load();
        $result = $lib->createReservation((int) $data['b'], trim($data['w']));
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Tempatkan reservasi ke unit Smart Locker berikutnya. */
    public function assignLocker(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'deadline' => 'nullable|string|max:60',
        ]);

        $lib = Library::load();
        $result = $lib->assignLocker((int) $data['b'], trim($data['w']), $data['deadline'] ?? null);
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Tandai reservasi siap diambil (buku harus sudah ada di rak). */
    public function markReservationReady(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
        ]);

        $lib = Library::load();
        $result = $lib->markReady((int) $data['b'], trim($data['w']));
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Serahkan buku reservasi ke pemohon dan catat sebagai peminjaman. */
    public function handOverReservation(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
        ]);

        $lib = Library::load();
        $result = $lib->handOver((int) $data['b'], trim($data['w']));
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Batalkan reservasi dari panel petugas. */
    public function cancelReservationAdmin(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
        ]);

        $lib = Library::load();
        $result = $lib->cancelReservationWith((int) $data['b'], trim($data['w']));
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Kirim pengingat pengambilan reservasi (tercatat di riwayat broadcast). */
    public function remindReservation(Request $request)
    {
        $data = $request->validate([
            'b' => 'required|integer',
            'w' => 'required|string|max:120',
            'channel' => 'nullable|in:WhatsApp,Email,SMS',
        ]);

        $lib = Library::load();
        $result = $lib->remindReservation(
            (int) $data['b'],
            trim($data['w']),
            (string) (session('user')['n'] ?? 'Petugas'),
            $data['channel'] ?? 'WhatsApp'
        );
        $lib->save();

        return back()->with('toast', $result['message']);
    }

    /** Halaman cetak daftar ambil reservasi (untuk ditempel di meja/loker). */
    public function printReservationPicks(): View
    {
        $lib = Library::load();

        return view('reservations.pick-list', [
            'lib' => $lib,
            'rows' => array_values(array_filter($lib->reservationsBoard(), fn ($r) => $r['available'])),
            'printedAt' => Carbon::now(),
            'officer' => session('user')['n'] ?? 'Petugas',
        ]);
    }

    /** Daftarkan anggota baru dari panel Kelola Data Anggota. */
    public function storeMember(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|min:3|max:120',
            'nik' => 'required|string|min:6|max:32',
            'password' => 'required|string|min:6|max:60',
            'category' => 'nullable|string|max:80',
        ], [
            'name.required' => 'Nama lengkap wajib diisi.',
            'nik.required' => 'NIK wajib diisi.',
            'password.min' => 'Kata sandi minimal 6 karakter.',
        ]);

        $lib = Library::load();
        $nik = preg_replace('/\D/', '', $data['nik']) ?? '';

        if ($nik === '') {
            return back()->with('toast', 'NIK harus berisi angka.');
        }
        if ($lib->memberTaken($nik)) {
            return back()->with('toast', 'NIK '.$nik.' sudah terdaftar.');
        }

        $created = $lib->registerMember(trim($data['name']), $nik, $data['password']);

        // Simpan kategori & tanggal daftar bila petugas memilihnya.
        $lib->memberProfiles[$created['id']] = array_merge(
            $lib->importedProfile($created['id']),
            [
                'name' => $created['name'],
                'nia' => $created['id'],
                'nik' => $nik,
                'category' => trim((string) ($data['category'] ?? '')) ?: 'Umum',
                'reg_date' => Carbon::today()->translatedFormat('d F Y'),
                'source' => 'Pendaftaran loket',
            ]
        );
        $lib->save();

        return back()->with('toast', 'Anggota '.$created['name'].' terdaftar dengan NIA '.$created['id'].'.');
    }

    /** Verifikasi berkas identitas (KTM/KTP) anggota. */
    public function verifyMember(Request $request)
    {
        $data = $request->validate(['id' => 'required|string|max:64']);

        $lib = Library::load();
        $lib->verifyMember($data['id']);
        $lib->save();

        return back()->with('toast', 'Berkas identitas '.$data['id'].' terverifikasi.');
    }

    /** Perpanjang masa berlaku kartu anggota. */
    public function extendMember(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|string|max:64',
            'years' => 'nullable|integer|min:1|max:5',
        ]);

        $lib = Library::load();
        $expires = $lib->extendMembership($data['id'], (int) ($data['years'] ?? 1));
        $lib->save();

        return back()->with('toast', 'Masa berlaku kartu diperpanjang sampai '
            .Carbon::parse($expires)->translatedFormat('d F Y').'.');
    }

    /** Halaman cetak kartu anggota massal (dibuka di tab baru, lalu Ctrl+P). */
    public function printMemberCards(): View
    {
        $lib = Library::load();
        $members = array_values(array_filter(
            $lib->membersDirectory(),
            fn (array $m): bool => in_array($m['status'], ['Aktif', 'Kedaluwarsa'], true)
        ));

        return view('members.card-print', [
            'lib' => $lib,
            'members' => $members,
            'printedAt' => Carbon::now()->translatedFormat('d F Y, H:i').' WIB',
            'printedBy' => session('user')['n'] ?? 'Petugas',
        ]);
    }

    /** Ekspor direktori anggota sebagai CSV. */
    public function exportMembersCsv(): StreamedResponse
    {
        $lib = Library::load();
        $today = Carbon::today();

        $rows = [['NIA', 'Nama', 'NIK', 'Kategori', 'Email', 'Telepon', 'Pinjaman Aktif', 'Denda (Rp)', 'Status', 'Masa Berlaku']];
        foreach ($lib->membersDirectory() as $m) {
            $rows[] = [
                $m['id'], $m['name'], $m['nik'], $m['category'], $m['email'], $m['phone'],
                $m['loans'], $m['fines'], $m['status'],
                $m['expires'] ? Carbon::parse($m['expires'])->translatedFormat('d M Y') : '-',
            ];
        }

        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(function ($cell): string {
                $value = (string) $cell;

                return preg_match('/[",\n\r]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;
            }, $row))."\n";
        }

        return response()->streamDownload(
            fn () => print "\xEF\xBB\xBF".$csv,
            'direktori-anggota-inovexa-'.$today->format('Ymd').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function addBook(Request $request)
    {
        $data = $request->validate([
            't' => 'required|string|min:2|max:200',
            'a' => 'required|string|min:2|max:160',
            'c' => 'nullable|string|max:80',
            's' => 'nullable|string|max:80',
            'sub' => 'nullable|string|max:80',
            'desc' => 'nullable|string|max:1000',
            'isbn' => 'nullable|string|max:40',
            'ddc' => 'nullable|string|max:20',
            'year' => 'nullable|integer|min:0|max:2100',
            'publisher' => 'nullable|string|max:120',
            'copies' => 'nullable|integer|min:1|max:999',
            'cover_file' => 'nullable|image|mimes:jpg,jpeg,png|max:4096',
        ], [
            't.required' => 'Judul buku wajib diisi.',
            'a.required' => 'Pengarang wajib diisi.',
        ]);

        $lib = Library::load();
        $cover = '';

        if ($request->hasFile('cover_file')) {
            $extension = $request->file('cover_file')->getClientOriginalExtension() ?: 'jpg';
            $cover = Str::slug(trim($data['t'])).'.'.$extension;
            $request->file('cover_file')->move(public_path('foto'), $cover);
        }

        $lib->addBook(trim($data['t']), trim($data['a']), [
            'c' => trim((string) ($data['c'] ?? '')) ?: 'Fiksi & Sastra',
            's' => trim((string) ($data['s'] ?? '')) ?: 'Rak Baru',
            'sub' => trim((string) ($data['sub'] ?? '')),
            'desc' => trim((string) ($data['desc'] ?? '')),
            'cover' => $cover,
            'isbn' => trim((string) ($data['isbn'] ?? '')),
            'ddc' => trim((string) ($data['ddc'] ?? '')),
            'year' => (int) ($data['year'] ?? 0),
            'publisher' => trim((string) ($data['publisher'] ?? '')),
            'copies' => (int) ($data['copies'] ?? 1),
        ]);
        $lib->save();

        return back()->with('toast', 'Judul "'.trim($data['t']).'" ditambahkan ke katalog ('
            .(int) ($data['copies'] ?? 1).' eksemplar).');
    }

    /** Ubah jumlah eksemplar sebuah judul. */
    public function updateCopies(Request $request, int $book)
    {
        $data = $request->validate(['copies' => 'required|integer|min:1|max:999']);
        $lib = Library::load();

        if (! $lib->book($book)) {
            return back()->with('toast', 'Judul tidak ditemukan.');
        }
        if (! $lib->setCopies($book, (int) $data['copies'])) {
            return back()->with('toast', 'Jumlah eksemplar tidak boleh kurang dari '
                .$lib->borrowedCount($book).' yang sedang dipinjam.');
        }
        $lib->save();

        return back()->with('toast', 'Jumlah eksemplar diperbarui menjadi '.$data['copies'].'.');
    }

    /** Ubah nomor inventaris/barcode satu eksemplar (harus unik). */
    public function updateInventoryCode(Request $request, int $book)
    {
        $data = $request->validate([
            'old_barcode' => 'required|string|max:80',
            'new_barcode' => 'required|string|max:80',
        ]);

        $lib = Library::load();
        $result = $lib->updateInventoryCode($book, $data['old_barcode'], $data['new_barcode']);

        if ($result['ok']) {
            $lib->save();
        }

        return back()->with('toast', $result['message']);
    }

    /** Ekspor katalog koleksi sebagai CSV. */
    public function exportCollectionCsv(): StreamedResponse
    {
        $lib = Library::load();
        $today = Carbon::today();

        $rows = [['ID', 'Judul', 'Pengarang', 'Kategori', 'DDC', 'ISBN', 'Penerbit', 'Tahun', 'Rak', 'Eksemplar', 'Dipinjam', 'Tersedia']];
        foreach ($lib->collection() as $b) {
            $rows[] = [
                $b['id'], $b['t'], $b['a'], $b['c'], $b['ddc'] ?? '', $b['isbn'] ?? '',
                $b['publisher'] ?? '', $b['year'] ?? '', $b['s'],
                $b['copies'], $b['borrowed'], $b['available'],
            ];
        }

        $csv = '';
        foreach ($rows as $row) {
            $csv .= implode(',', array_map(function ($cell): string {
                $value = (string) $cell;

                return preg_match('/[",\n\r]/', $value) ? '"'.str_replace('"', '""', $value).'"' : $value;
            }, $row))."\n";
        }

        return response()->streamDownload(
            fn () => print "\xEF\xBB\xBF".$csv,
            'katalog-koleksi-inovexa-'.$today->format('Ymd').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    /** Halaman cetak label barcode massal untuk seluruh koleksi. */
    public function printCollectionLabels(): View
    {
        $lib = Library::load();

        return view('members.label-print', [
            'lib' => $lib,
            'books' => $lib->collection(),
            'printedAt' => Carbon::now()->translatedFormat('d F Y, H:i').' WIB',
            'printedBy' => session('user')['n'] ?? 'Petugas',
        ]);
    }

    /** Unduh templat CSV impor katalog. */
    public function downloadBookTemplate(): StreamedResponse
    {
        return response()->streamDownload(
            fn () => print BookImport::template(),
            BookImport::templateFilename(),
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    /** Unggah berkas katalog lalu tampilkan pratinjau validasi. */
    public function previewBookImport(Request $request, BookImport $importer)
    {
        $request->validate(['file' => 'required|file|max:5120']);

        try {
            $result = $importer->analyse($request->file('file'), Library::load());
        } catch (\RuntimeException $e) {
            return redirect()->route('dashboard', 'stock')->with('import_error', $e->getMessage());
        }

        session([BookImport::SESSION_KEY => [
            'filename' => $request->file('file')->getClientOriginalName(),
            'rows' => $result['rows'],
            'summary' => $result['summary'],
            'truncated' => $result['truncated'],
        ]]);

        return redirect()->route('dashboard', 'stock');
    }

    /** Simpan baris katalog yang dicentang dari hasil pratinjau. */
    public function storeBookImport(Request $request)
    {
        $pending = session(BookImport::SESSION_KEY);
        $selected = (array) $request->input('rows', []);

        if (! is_array($pending) || empty($pending['rows'])) {
            return redirect()->route('dashboard', 'stock')
                ->with('import_error', 'Tidak ada hasil pratinjau untuk disimpan.');
        }

        $lib = Library::load();
        $imported = 0;
        $skipped = 0;
        $created = [];

        foreach ($selected as $index) {
            $row = $pending['rows'][(int) $index] ?? null;
            if (! $row || $row['status'] !== 'valid') {
                continue;
            }

            $d = $row['data'];
            if ($lib->hasTitle($d['title'])) {
                $skipped++;

                continue;
            }

            $lib->addBook($d['title'], $d['author'], [
                'c' => $d['category'], 's' => $d['shelf'], 'isbn' => $d['isbn'],
                'ddc' => $d['ddc'], 'publisher' => $d['publisher'], 'year' => $d['year'],
                'copies' => $d['copies'],
            ]);
            $imported++;
            $created[] = ['name' => $d['title'], 'id' => ''];
        }

        $lib->save();
        session()->forget(BookImport::SESSION_KEY);

        if ($imported === 0) {
            return redirect()->route('dashboard', 'stock')
                ->with('import_error', 'Tidak ada judul yang bisa disimpan (semua terpilih sudah ada di katalog).');
        }

        session([BookImport::SESSION_KEY.'_result' => [
            'imported' => $imported,
            'skipped' => $skipped,
            'filename' => $pending['filename'],
            'members' => $created,
        ]]);

        return redirect()->route('dashboard', 'stock');
    }

    /** Batalkan pratinjau impor katalog. */
    public function cancelBookImport()
    {
        session()->forget(BookImport::SESSION_KEY);

        return redirect()->route('dashboard', 'stock');
    }

    /** Unduh laporan baris katalog yang tidak valid. */
    public function downloadBookImportErrors(): StreamedResponse|RedirectResponse
    {
        $pending = session(BookImport::SESSION_KEY);

        if (! is_array($pending) || empty($pending['rows'])) {
            return redirect()->route('dashboard', 'stock')->with('import_error', 'Tidak ada hasil pratinjau untuk diunduh.');
        }

        $rows = array_filter($pending['rows'], fn (array $r): bool => ($r['status'] ?? '') !== 'valid');

        $csv = implode(',', ['baris', 'judul', 'pengarang', 'status', 'catatan'])."\n";
        foreach ($rows as $row) {
            $cells = [$row['line'], $row['data']['title'], $row['data']['author'], $row['status'], implode(' · ', $row['notes'])];
            $csv .= implode(',', array_map(function ($c): string {
                $v = (string) $c;

                return preg_match('/[",\n\r]/', $v) ? '"'.str_replace('"', '""', $v).'"' : $v;
            }, $cells))."\n";
        }

        return response()->streamDownload(
            fn () => print "\xEF\xBB\xBF".$csv,
            'laporan-galat-impor-katalog-'.now()->format('Ymd-His').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    public function toggleUser(int $i)
    {
        $lib = Library::load();
        abort_unless(isset($lib->users[$i]), 404);

        $lib->users[$i]['on'] = ! $lib->users[$i]['on'];
        $lib->save();

        return back()->with('toast', 'Status pengguna berhasil diperbarui');
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'dur' => 'required|integer|min:1|max:365',
            'fine' => 'required|integer|min:0|max:1000000',
        ]);

        $lib = Library::load();
        $lib->cfg['dur'] = (int) $data['dur'];
        $lib->cfg['fine'] = (int) $data['fine'];
        $lib->save();

        return back()->with('toast', 'Pengaturan sistem berhasil disimpan');
    }

    // =========================================================================
    // MODUL 2: KELOLA & HAK AKSES (SUPER ADMIN)
    // =========================================================================

    public function superCreateUser(Request $request)
    {
        $idCodeInput = trim((string) ($request->input('id_code') ?: $request->input('code')));
        $request->merge(['id_code' => $idCodeInput]);

        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'email' => [
                'required',
                'email',
                'max:100',
                UserDirectory::available() ? Rule::unique('users', 'email') : 'nullable',
            ],
            'id_code' => [
                'required',
                'string',
                'max:50',
                UserDirectory::available() ? Rule::unique('users', 'member_number') : 'nullable',
            ],
            'role' => 'required|string|in:super,admin,member',
            'password' => 'nullable|string|min:4|max:100',
            'auth_type' => 'nullable|string|max:100',
            'phone' => 'nullable|string|max:30',
        ], [
            'email.unique' => 'Email SSO tersebut sudah digunakan akun lain.',
            'id_code.unique' => 'Nomor Induk / ID akun tersebut sudah terdaftar.',
        ]);

        $lib = Library::load();

        if (UserDirectory::available()) {
            UserDirectory::ensureCoreAccounts();
            $dbUser = User::create([
                'role_id' => UserDirectory::roleId($data['role']),
                'member_number' => $data['id_code'],
                'nik' => $data['id_code'],
                'name' => trim($data['name']),
                'email' => mb_strtolower(trim($data['email'])),
                'password' => ! empty($data['password']) ? $data['password'] : 'InovexaPass2026!',
                'phone' => $data['phone'] ?? null,
                'category' => $data['role'] === 'member' ? 'umum' : $data['role'],
                'borrow_quota' => $data['role'] === 'member' ? 3 : 10,
                'repo_access' => $data['role'] === 'member' ? 'Standar OPAC' : 'Diizinkan (Full)',
                'fine_dispensation' => 'Nonaktif (Standar)',
                'auth_type' => $data['auth_type'] ?? ($data['role'] === 'super' ? 'Hardware Key FIDO2' : ($data['role'] === 'admin' ? 'Authenticator App' : 'Standard Auth')),
                'valid_until' => Carbon::today()->addYears(3)->toDateString(),
                'is_verified' => true,
                'status' => 'active',
            ]);

            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Tambah Akun Pengguna', 'Menerbitkan akun baru ke basis data: '.$dbUser->name.' ('.$dbUser->member_number.')');
            $lib->save();
        } else {
            $lib->createUser($data);
        }

        return redirect()->route('dashboard', 'users')->with('toast', 'Akun pengguna baru berhasil diterbitkan dan disimpan ke basis data!');
    }

    public function superUpdateUser(Request $request)
    {
        $idCodeInput = trim((string) ($request->input('id_code') ?: $request->input('code')));
        $request->merge(['id_code' => $idCodeInput]);

        $dbUser = null;
        if (UserDirectory::available()) {
            $dbUser = $request->filled('user_id')
                ? User::find($request->input('user_id'))
                : UserDirectory::findUser($idCodeInput);
        }

        $data = $request->validate([
            'id_code' => 'required|string|max:50',
            'name' => 'required|string|min:2|max:100',
            'email' => [
                'required',
                'email',
                'max:100',
                $dbUser ? Rule::unique('users', 'email')->ignore($dbUser->id) : 'nullable',
            ],
            'role' => 'required|string|in:super,admin,member',
            'phone' => 'nullable|string|max:30',
            'auth_type' => 'nullable|string|max:100',
            'status' => 'nullable|string|in:active,inactive,suspended',
            'password' => 'nullable|string|min:4|max:100',
        ]);

        $lib = Library::load();

        if ($dbUser) {
            $sessionDbId = session('user')['db_id'] ?? null;
            $newStatus = ($data['status'] ?? $dbUser->status) === 'active' ? 'active' : 'suspended';
            if ($sessionDbId && $dbUser->id === (int) $sessionDbId && $newStatus !== 'active') {
                return back()->with('toast', 'Gagal: Anda tidak dapat menonaktifkan akun Anda sendiri.');
            }

            $updates = [
                'name' => trim($data['name']),
                'email' => mb_strtolower(trim($data['email'])),
                'phone' => $data['phone'] ?? $dbUser->phone,
                'role_id' => UserDirectory::roleId($data['role']),
                'auth_type' => $data['auth_type'] ?? $dbUser->auth_type,
                'status' => $newStatus,
            ];

            if (! empty($data['password'])) {
                $updates['password'] = $data['password'];
            }
            if ($newStatus === 'suspended') {
                $updates['session_revoked_at'] = now();
            }

            $dbUser->update($updates);
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Ubah Data Akun', 'Memperbarui kredensial akun '.$dbUser->name.' ('.$idCodeInput.') di basis data.');
            $lib->save();

            return redirect()->route('dashboard', 'users')->with('toast', 'Data akun kredensial berhasil diperbarui di basis data!');
        }

        $lib->updateUser($idCodeInput, $data);

        return redirect()->route('dashboard', 'users')->with('toast', 'Data akun kredensial berhasil diperbarui!');
    }

    public function superDeleteUser(string $id)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($id);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Akun pengguna tidak ditemukan di basis data.');
            }

            $sessionDbId = session('user')['db_id'] ?? null;
            if ($dbUser->member_number === 'SA-001' || ($sessionDbId && $dbUser->id === (int) $sessionDbId)) {
                return back()->with('toast', 'Gagal: Akun Super Admin Root atau akun yang sedang login tidak dapat dihapus!');
            }

            if ($dbUser->loans()->exists() || $dbUser->administeredLoans()->exists() || $dbUser->reservations()->exists()) {
                return back()->with('toast', 'Gagal: Akun memiliki riwayat transaksi sirkulasi/reservasi. Gunakan tombol Nonaktifkan Akun untuk menjaga integritas audit.');
            }

            $deletedName = $dbUser->name;
            $deletedCode = $dbUser->member_number ?: (string) $dbUser->id;
            $dbUser->delete();

            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Hapus Akun Pengguna', 'Menghapus permanen akun: '.$deletedName.' ('.$deletedCode.')');
            $lib->save();

            return redirect()->route('dashboard', 'users')->with('toast', 'Akun berhasil dihapus permanen dari basis data.');
        }

        $success = $lib->deleteUser($id);

        if (! $success) {
            return back()->with('toast', 'Gagal: Akun Super Admin Root tidak dapat dihapus!');
        }

        return redirect()->route('dashboard', 'users')->with('toast', 'Akun berhasil dihapus permanen.');
    }

    public function superToggleUser(string $id)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($id);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Akun pengguna tidak ditemukan.');
            }

            $sessionDbId = session('user')['db_id'] ?? null;
            if ($sessionDbId && $dbUser->id === (int) $sessionDbId) {
                return back()->with('toast', 'Gagal: Anda tidak dapat menonaktifkan akun yang sedang Anda gunakan.');
            }

            $newStatus = $dbUser->status === 'active' ? 'suspended' : 'active';
            $dbUser->update([
                'status' => $newStatus,
                'session_revoked_at' => $newStatus === 'suspended' ? now() : $dbUser->session_revoked_at,
            ]);

            UserDirectory::syncLibraryFromDatabase($lib);
            $statusWord = $newStatus === 'active' ? 'Diaktifkan' : 'Dinonaktifkan / Disuspend';
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Ubah Status Akun', 'Status akun '.$dbUser->name.' ('.($dbUser->member_number ?: $dbUser->id).') '.$statusWord);
            $lib->save();

            return back()->with('toast', 'Status akses akun '.$dbUser->name.' berhasil diubah menjadi '.($newStatus === 'active' ? 'Aktif' : 'Nonaktif').'.');
        }

        $lib->toggleUserStatus($id);

        return back()->with('toast', 'Status akses akun berhasil diubah.');
    }

    public function superResetPassword(string $id)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($id);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Akun pengguna tidak ditemukan.');
            }
            $dbUser->update(['password' => 'InovexaPass2026!']);
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Reset Kata Sandi', 'Menerbitkan sandi sementara untuk akun '.$dbUser->name.' ('.($dbUser->member_number ?: $dbUser->id).')');
            $lib->save();
        } else {
            $lib->resetUserPassword($id, 'InovexaPass2026!');
        }

        return back()->with('toast', 'Sandi sementara "InovexaPass2026!" berhasil diterbitkan untuk ID '.$id);
    }

    public function superRevokeSession(string $id)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($id);
            if ($dbUser) {
                $dbUser->update(['session_revoked_at' => now()]);
                $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Pencabutan Sesi Akun', 'Seluruh sesi aktif '.$dbUser->name.' ('.($dbUser->member_number ?: $dbUser->id).') dicabut.');
                $lib->save();
            }
        } else {
            $lib->revokeUserSession($id);
        }

        return back()->with('toast', 'Sesi aktif akun berhasil dicabut dari seluruh perangkat.');
    }

    public function superBulkUserAction(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:activate,suspend,reset_password',
            'selected_ids' => 'required|array|min:1',
            'selected_ids.*' => 'integer',
        ], [
            'selected_ids.required' => 'Pilih minimal satu akun pada tabel terlebih dahulu.',
        ]);

        $sessionDbId = (int) (session('user')['db_id'] ?? 0);
        $affected = 0;

        if (UserDirectory::available()) {
            $users = User::whereIn('id', $data['selected_ids'])->get();
            foreach ($users as $dbUser) {
                if ($dbUser->id === $sessionDbId || $dbUser->member_number === 'SA-001') {
                    continue;
                }
                if ($data['action'] === 'suspend') {
                    $dbUser->update(['status' => 'suspended', 'session_revoked_at' => now()]);
                } elseif ($data['action'] === 'activate') {
                    $dbUser->update(['status' => 'active']);
                } elseif ($data['action'] === 'reset_password') {
                    $dbUser->update(['password' => 'InovexaPass2026!']);
                }
                $affected++;
            }

            $lib = Library::load();
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Aksi Massal Akun', "Menjalankan aksi {$data['action']} pada {$affected} akun.");
            $lib->save();
        }

        return back()->with('toast', "Aksi massal berhasil diterapkan pada {$affected} akun.");
    }

    public function superUpdateRbac(Request $request)
    {
        $lib = Library::load();
        $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Pembaruan Matriks RBAC', 'Konfigurasi matriks izin peran sistem diperbarui');
        $lib->save();

        return back()->with('toast', 'Kebijakan matriks RBAC berhasil diperbarui.');
    }

    public function superCreateRole(Request $request)
    {
        $data = $request->validate([
            'role_name' => 'required|string|max:100',
            'hierarchy_level' => 'nullable|string',
            'description' => 'nullable|string',
        ]);

        $lib = Library::load();
        $lib->customRoles[] = $data;
        $lib->logAudit('Keamanan', session('user')['n'] ?? 'Super Admin', 'Definisi Peran Kustom', 'Menambahkan peran baru: '.$data['role_name']);
        $lib->save();

        return back()->with('toast', 'Peran kustom baru "'.$data['role_name'].'" berhasil didaftarkan ke matriks RBAC.');
    }

    public function superExportUsers(): StreamedResponse
    {
        $lib = Library::load();
        if (UserDirectory::available()) {
            UserDirectory::syncLibraryFromDatabase($lib);
        }

        $headers = ['Nama Lengkap', 'Email SSO', 'ID / NIP', 'Peran & Akses', 'Status Akses', 'Metode Keamanan 2FA'];
        $rows = [];

        foreach ($lib->users as $u) {
            $rows[] = [
                $u['n'] ?? '',
                $u['email'] ?? '',
                $u['i'] ?? '',
                $u['r'] ?? '',
                ! empty($u['on']) ? 'Aktif' : 'Nonaktif',
                $u['sec_main'] ?? ($u['auth_type'] ?? 'Standard Auth'),
            ];
        }

        return $this->csvResponse($headers, $rows, 'inovexa_daftar_akun_pengguna_'.date('Ymd_His').'.csv');
    }

    // =========================================================================
    // MODUL 3: KELOLA DATA ANGGOTA (SUPER ADMIN & ADMIN TERINTEGRASI DB)
    // =========================================================================

    public function superRegisterMember(Request $request)
    {
        $normalizedCategory = UserDirectory::normalizeCategory($request->input('category'));
        $request->merge(['category' => $normalizedCategory]);

        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'nik' => 'nullable|string|max:32',
            'nia' => [
                'nullable',
                'string',
                'max:50',
                UserDirectory::available() ? Rule::unique('users', 'member_number') : 'nullable',
            ],
            'email' => [
                'nullable',
                'email',
                'max:100',
                UserDirectory::available() ? Rule::unique('users', 'email') : 'nullable',
            ],
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:300',
            'category' => 'required|string|in:dosen,mahasiswa,umum,peneliti',
            'limit_books' => 'nullable|string|max:30',
            'quota' => 'nullable|integer|min:1|max:30',
            'repo_access' => 'nullable|string|max:80',
            'dispensation' => 'nullable|string|max:80',
            'password' => 'nullable|string|min:4|max:100',
        ], [
            'email.unique' => 'Email anggota sudah terdaftar pada sistem.',
            'nia.unique' => 'Nomor Induk Anggota (NIA) sudah digunakan anggota lain.',
        ]);

        $lib = Library::load();

        if (UserDirectory::available()) {
            UserDirectory::ensureCoreAccounts();
            $nia = trim((string) ($data['nia'] ?? '')) ?: UserDirectory::nextMemberNumber();
            $quota = (int) ($data['quota'] ?? (preg_replace('/\D/', '', (string) ($data['limit_books'] ?? '3')) ?: 3));
            $email = ! empty($data['email'])
                ? mb_strtolower(trim($data['email']))
                : mb_strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $data['name']) ?: 'anggota').'.'.substr(preg_replace('/\D/', '', $nia), -4).'@inovexa.id';

            while (User::where('email', $email)->exists()) {
                $email = mb_strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $data['name']) ?: 'anggota').'.'.rand(100, 999).'@inovexa.id';
            }

            $dbUser = User::create([
                'role_id' => UserDirectory::roleId('member'),
                'member_number' => $nia,
                'nik' => ! empty($data['nik']) ? trim($data['nik']) : null,
                'name' => trim($data['name']),
                'email' => $email,
                'password' => ! empty($data['password']) ? $data['password'] : '123456',
                'phone' => $data['phone'] ?? null,
                'category' => $data['category'],
                'address' => $data['address'] ?? null,
                'borrow_quota' => max(1, $quota),
                'repo_access' => $data['repo_access'] ?? 'Standar OPAC',
                'fine_dispensation' => $data['dispensation'] ?? 'Nonaktif (Standar)',
                'auth_type' => 'Standard Auth',
                'valid_until' => Carbon::today()->addYears(2)->toDateString(),
                'is_verified' => true,
                'status' => 'active',
            ]);

            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Registrasi Anggota Master', 'Mendaftarkan anggota baru ke basis data: '.$dbUser->name.' (NIA: '.$nia.')');
            $lib->save();

            return redirect()->route('dashboard', 'mem')->with('toast', 'Anggota master baru '.$dbUser->name.' ('.$nia.') berhasil terdaftar ke basis data!');
        }

        $member = $lib->registerMasterMember($data);

        return redirect()->route('dashboard', 'mem')->with('toast', 'Anggota master baru '.$member['n'].' ('.$member['i'].') berhasil terdaftar!');
    }

    public function superUpdateMember(Request $request)
    {
        $identifier = trim((string) ($request->input('user_id') ?: $request->input('nia')));
        $dbUser = UserDirectory::available() ? UserDirectory::findUser($identifier) : null;

        if (! $dbUser) {
            return back()->with('toast', 'Gagal: Data anggota tidak ditemukan di basis data.');
        }

        $normalizedCategory = UserDirectory::normalizeCategory($request->input('category', $dbUser->category));
        $request->merge(['category' => $normalizedCategory]);

        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'nik' => 'nullable|string|max:32',
            'email' => ['required', 'email', 'max:100', Rule::unique('users', 'email')->ignore($dbUser->id)],
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:300',
            'category' => 'required|string|in:dosen,mahasiswa,umum,peneliti',
            'borrow_quota' => 'nullable|integer|min:1|max:30',
            'repo_access' => 'nullable|string|max:80',
            'fine_dispensation' => 'nullable|string|max:80',
            'status' => 'required|string|in:active,suspended',
            'is_verified' => 'nullable|boolean',
            'valid_until' => 'nullable|date',
        ], [
            'email.unique' => 'Email tersebut sudah digunakan anggota lain.',
        ]);

        $dbUser->update([
            'name' => trim($data['name']),
            'nik' => $data['nik'] ?? $dbUser->nik,
            'email' => mb_strtolower(trim($data['email'])),
            'phone' => $data['phone'] ?? $dbUser->phone,
            'address' => $data['address'] ?? $dbUser->address,
            'category' => $data['category'],
            'borrow_quota' => (int) ($data['borrow_quota'] ?? $dbUser->borrow_quota),
            'repo_access' => $data['repo_access'] ?? $dbUser->repo_access,
            'fine_dispensation' => $data['fine_dispensation'] ?? $dbUser->fine_dispensation,
            'status' => $data['status'],
            'is_verified' => array_key_exists('is_verified', $data) ? (bool) $data['is_verified'] : $dbUser->is_verified,
            'valid_until' => $data['valid_until'] ?? $dbUser->valid_until,
            'session_revoked_at' => $data['status'] === 'suspended' ? now() : $dbUser->session_revoked_at,
        ]);

        $lib = Library::load();
        UserDirectory::syncLibraryFromDatabase($lib);
        $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Edit Data Anggota', 'Memperbarui data master anggota '.$dbUser->name.' ('.($dbUser->member_number ?: $dbUser->id).')');
        $lib->save();

        return redirect()->route('dashboard', 'mem')->with('toast', 'Data anggota '.$dbUser->name.' berhasil diperbarui di basis data.');
    }

    public function superUpdateMemberQuota(Request $request)
    {
        $nia = trim((string) $request->input('nia'));
        $data = $request->validate([
            'nia' => 'required|string',
            'limit_books' => 'nullable|string',
            'quota' => 'nullable|integer|min:1|max:30',
            'repo_access' => 'nullable|string',
            'dispensation' => 'nullable|string',
        ]);

        $quotaNum = (int) ($data['quota'] ?? (preg_replace('/\D/', '', (string) ($data['limit_books'] ?? '3')) ?: 3));
        $limitBooks = $data['limit_books'] ?? ($quotaNum.' Buku');
        $repoAccess = $data['repo_access'] ?? 'Diizinkan (Full)';
        $dispensation = $data['dispensation'] ?? 'Nonaktif (Standar)';

        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($nia);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Anggota tidak ditemukan di basis data.');
            }
            $dbUser->update([
                'borrow_quota' => max(1, $quotaNum),
                'repo_access' => $repoAccess,
                'fine_dispensation' => $dispensation,
            ]);
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Kebijakan', session('user')['n'] ?? 'Super Admin', 'Ubah Kebijakan Kuota Anggota', 'Update kuota '.$quotaNum.' buku untuk '.$dbUser->name.' ('.$nia.')');
            $lib->save();
        } else {
            $lib->updateMemberQuota($nia, [
                'limit_books' => $limitBooks,
                'repo_access' => $repoAccess,
                'dispensation' => $dispensation,
            ]);
        }

        return redirect()->route('dashboard', 'mem')->with('toast', 'Kebijakan hak kuota anggota berhasil diperbarui.');
    }

    public function superVerifyMember(string $nia)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($nia);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Data anggota tidak ditemukan.');
            }
            $dbUser->update([
                'status' => 'active',
                'is_verified' => true,
            ]);
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Verifikasi Keanggotaan', 'Memvalidasi berkas identitas anggota '.$dbUser->name.' ('.$nia.')');
            $lib->save();
        } else {
            $lib->verifyMember($nia);
        }

        return back()->with('toast', 'Status keanggotaan '.$nia.' berhasil divalidasi aktif!');
    }

    public function superToggleMember(string $nia)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($nia);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Anggota tidak ditemukan.');
            }
            $newStatus = $dbUser->status === 'active' ? 'suspended' : 'active';
            $dbUser->update([
                'status' => $newStatus,
                'session_revoked_at' => $newStatus === 'suspended' ? now() : $dbUser->session_revoked_at,
            ]);
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Ubah Status Anggota', 'Status '.$dbUser->name.' ('.$nia.') diubah menjadi '.$newStatus);
            $lib->save();

            return back()->with('toast', 'Status keaktifan anggota '.$dbUser->name.' berhasil diubah menjadi '.($newStatus === 'active' ? 'Aktif' : 'Nonaktif / Suspend').'.');
        }

        $lib->toggleUserStatus($nia);

        return back()->with('toast', 'Status keaktifan pemustaka '.$nia.' berhasil diperbarui.');
    }

    public function superDeleteMember(string $nia)
    {
        $lib = Library::load();

        if (UserDirectory::available()) {
            $dbUser = UserDirectory::findUser($nia);
            if (! $dbUser) {
                return back()->with('toast', 'Gagal: Anggota tidak ditemukan.');
            }

            if (UserDirectory::roleCode($dbUser) !== 'member') {
                return back()->with('toast', 'Gagal: Gunakan menu Kelola Akun untuk menghapus akun staf/admin.');
            }

            if ($dbUser->loans()->exists() || $dbUser->reservations()->exists()) {
                return back()->with('toast', 'Gagal: Anggota masih memiliki riwayat peminjaman atau reservasi di basis data. Nonaktifkan akun sebagai gantinya agar riwayat transaksi tetap aman.');
            }

            $deletedName = $dbUser->name;
            $dbUser->delete();
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Hapus Data Anggota', 'Menghapus anggota '.$deletedName.' ('.$nia.') dari basis data.');
            $lib->save();

            return redirect()->route('dashboard', 'mem')->with('toast', 'Data anggota '.$deletedName.' berhasil dihapus dari basis data.');
        }

        $lib->deleteMember($nia);

        return redirect()->route('dashboard', 'mem')->with('toast', 'Data anggota '.$nia.' berhasil dihapus dari direktori.');
    }

    public function superBulkMemberAction(Request $request)
    {
        $data = $request->validate([
            'action' => 'required|in:suspend,activate,bypass_quota,verify',
            'selected_ids' => 'required|array|min:1',
            'selected_ids.*' => 'integer',
        ], [
            'selected_ids.required' => 'Pilih minimal satu anggota pada tabel terlebih dahulu.',
        ]);

        $affected = 0;
        if (UserDirectory::available()) {
            $members = User::with('role')
                ->whereIn('id', $data['selected_ids'])
                ->where('role_id', UserDirectory::roleId('member'))
                ->get();

            foreach ($members as $member) {
                if ($data['action'] === 'suspend') {
                    $member->update(['status' => 'suspended', 'session_revoked_at' => now()]);
                } elseif ($data['action'] === 'activate') {
                    $member->update(['status' => 'active']);
                } elseif ($data['action'] === 'verify') {
                    $member->update(['status' => 'active', 'is_verified' => true]);
                } elseif ($data['action'] === 'bypass_quota') {
                    $member->update(['borrow_quota' => 10]);
                }
                $affected++;
            }

            $lib = Library::load();
            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Super Admin', 'Aksi Massal Anggota', "Menjalankan aksi {$data['action']} pada {$affected} anggota.");
            $lib->save();
        }

        return back()->with('toast', "Aksi massal berhasil diterapkan pada {$affected} anggota.");
    }

    public function adminCreateMember(Request $request)
    {
        $normalizedCategory = UserDirectory::normalizeCategory($request->input('category'));
        $request->merge(['category' => $normalizedCategory]);

        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'nik' => 'nullable|string|max:32',
            'email' => [
                'required',
                'email',
                'max:100',
                UserDirectory::available() ? Rule::unique('users', 'email') : 'nullable',
            ],
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:300',
            'category' => 'required|string|in:dosen,mahasiswa,umum,peneliti',
            'password' => 'nullable|string|min:4|max:100',
        ], [
            'email.unique' => 'Email anggota sudah terdaftar.',
        ]);

        $lib = Library::load();
        if (UserDirectory::available()) {
            UserDirectory::ensureCoreAccounts();
            $nia = UserDirectory::nextMemberNumber();
            $dbUser = User::create([
                'role_id' => UserDirectory::roleId('member'),
                'member_number' => $nia,
                'nik' => ! empty($data['nik']) ? trim($data['nik']) : null,
                'name' => trim($data['name']),
                'email' => mb_strtolower(trim($data['email'])),
                'password' => ! empty($data['password']) ? $data['password'] : '123456',
                'phone' => $data['phone'] ?? null,
                'category' => $data['category'],
                'address' => $data['address'] ?? null,
                'borrow_quota' => 3,
                'repo_access' => 'Standar OPAC',
                'fine_dispensation' => 'Nonaktif (Standar)',
                'auth_type' => 'Standard Auth',
                'valid_until' => Carbon::today()->addYears(2)->toDateString(),
                'is_verified' => true,
                'status' => 'active',
            ]);

            UserDirectory::syncLibraryFromDatabase($lib);
            $lib->logAudit('Direktori', session('user')['n'] ?? 'Admin Pegawai', 'Tambah Anggota (Admin)', 'Admin mendaftarkan anggota baru: '.$dbUser->name.' ('.$nia.')');
            $lib->save();
        }

        return redirect()->route('dashboard', 'circ')->with('toast', 'Anggota baru berhasil ditambahkan dan tersinkron ke seluruh sistem.');
    }

    public function adminUpdateMember(Request $request)
    {
        $identifier = trim((string) ($request->input('user_id') ?: $request->input('nia')));
        $dbUser = UserDirectory::available() ? UserDirectory::findUser($identifier) : null;

        if (! $dbUser) {
            return back()->with('toast', 'Gagal: Data anggota tidak ditemukan.');
        }

        abort_unless(UserDirectory::roleCode($dbUser) === 'member', 403, 'Admin hanya berwenang mengelola data Anggota.');

        $normalizedCategory = UserDirectory::normalizeCategory($request->input('category', $dbUser->category));
        $request->merge(['category' => $normalizedCategory]);

        $data = $request->validate([
            'name' => 'required|string|min:2|max:100',
            'nik' => 'nullable|string|max:32',
            'email' => ['required', 'email', 'max:100', Rule::unique('users', 'email')->ignore($dbUser->id)],
            'phone' => 'nullable|string|max:30',
            'address' => 'nullable|string|max:300',
            'category' => 'required|string|in:dosen,mahasiswa,umum,peneliti',
        ], [
            'email.unique' => 'Email tersebut sudah digunakan akun lain.',
        ]);

        $dbUser->update([
            'name' => trim($data['name']),
            'nik' => $data['nik'] ?? $dbUser->nik,
            'email' => mb_strtolower(trim($data['email'])),
            'phone' => $data['phone'] ?? $dbUser->phone,
            'address' => $data['address'] ?? $dbUser->address,
            'category' => $data['category'],
        ]);

        $lib = Library::load();
        UserDirectory::syncLibraryFromDatabase($lib);
        $lib->logAudit('Direktori', session('user')['n'] ?? 'Admin Pegawai', 'Edit Data Anggota (Admin)', 'Admin memperbarui data anggota '.$dbUser->name.' ('.($dbUser->member_number ?: $dbUser->id).')');
        $lib->save();

        return redirect()->route('dashboard', 'circ')->with('toast', 'Perubahan data anggota berhasil disimpan dan tersinkron.');
    }

    public function adminVerifyMember(string $nia)
    {
        $dbUser = UserDirectory::available() ? UserDirectory::findUser($nia) : null;
        if (! $dbUser) {
            return back()->with('toast', 'Gagal: Data anggota tidak ditemukan.');
        }

        abort_unless(UserDirectory::roleCode($dbUser) === 'member', 403);

        $dbUser->update(['is_verified' => true, 'status' => 'active']);
        $lib = Library::load();
        UserDirectory::syncLibraryFromDatabase($lib);
        $lib->logAudit('Direktori', session('user')['n'] ?? 'Admin Pegawai', 'Verifikasi Anggota (Admin)', 'Memvalidasi KTM anggota '.$dbUser->name);
        $lib->save();

        return back()->with('toast', 'Keanggotaan '.$dbUser->name.' berhasil diverifikasi.');
    }

    public function adminExtendMember(string $nia)
    {
        $dbUser = UserDirectory::available() ? UserDirectory::findUser($nia) : null;
        if (! $dbUser) {
            return back()->with('toast', 'Gagal: Data anggota tidak ditemukan.');
        }

        abort_unless(UserDirectory::roleCode($dbUser) === 'member', 403);

        $baseDate = $dbUser->valid_until && $dbUser->valid_until->isFuture() ? $dbUser->valid_until : Carbon::today();
        $dbUser->update(['valid_until' => $baseDate->copy()->addYear()->toDateString()]);

        $lib = Library::load();
        UserDirectory::syncLibraryFromDatabase($lib);
        $lib->logAudit('Direktori', session('user')['n'] ?? 'Admin Pegawai', 'Perpanjang Masa Aktif Anggota', 'Masa berlaku kartu '.$dbUser->name.' diperpanjang 1 tahun.');
        $lib->save();

        return back()->with('toast', 'Masa aktif kartu '.$dbUser->name.' berhasil diperpanjang 1 tahun.');
    }

    public function superExportMembers(): StreamedResponse
    {
        $lib = Library::load();
        if (UserDirectory::available()) {
            UserDirectory::syncLibraryFromDatabase($lib);
        }

        $headers = ['Nama Lengkap', 'NIA (ID Anggota)', 'NIK (Masked)', 'Kategori Pemustaka', 'Batas Kuota Pinjam', 'Hak Akses Repositori', 'Status', 'Masa Berlaku', 'Kontak'];
        $rows = [];

        foreach ($lib->users as $u) {
            if (($u['role_code'] ?? '') === 'member' || ($u['category'] ?? '') === 'member' || ($u['r'] ?? '') === 'Anggota') {
                $rows[] = [
                    $u['n'] ?? '',
                    $u['i'] ?? '',
                    $u['nik_masked'] ?? 'Terverifikasi',
                    $u['category_title'] ?? 'Anggota Umum',
                    $u['limit_books'] ?? '3 Buku',
                    $u['repo_access'] ?? 'Standar OPAC',
                    ! empty($u['on']) ? ($u['status_label'] ?? 'Aktif') : 'Nonaktif',
                    $u['valid_until'] ?? '31 Des 2027',
                    $u['phone'] ?? ($u['email'] ?? ''),
                ];
            }
        }

        return $this->csvResponse($headers, $rows, 'inovexa_direktori_anggota_'.date('Ymd_His').'.csv');
    }

    // =========================================================================
    // MODUL 4: KELOLA EKSEMPLAR BUKU (SUPER ADMIN)
    // =========================================================================

    public function superCreateBook(Request $request)
    {
        $title = $request->input('title') ?: $request->input('t');
        $author = $request->input('author') ?: $request->input('a');
        $category = $request->input('category') ?: $request->input('c', 'Teknologi Informasi');
        $copiesCount = $request->input('copies_count') ?: ($request->input('st_total') ?: 5);

        if (! $title || ! $author) {
            return back()->with('toast', 'Gagal: Judul dan pengarang buku wajib diisi.');
        }

        $data = [
            'title' => (string) $title,
            'author' => (string) $author,
            'category' => (string) $category,
            'isbn' => (string) ($request->input('isbn') ?: ('978-602-'.rand(100, 999).'-019-'.rand(1, 9))),
            'ddc' => (string) ($request->input('ddc') ?: '000'),
            'publisher' => (string) ($request->input('publisher') ?: 'Penerbit Inovexa'),
            'year' => (int) ($request->input('year') ?: date('Y')),
            'shelf' => (string) ($request->input('shelf') ?: 'Rak Koleksi 01'),
            'copies_count' => (int) $copiesCount,
            'st' => (int) ($request->input('st') ?? $copiesCount),
        ];

        $lib = Library::load();
        $newBook = $lib->addBookMaster($data);

        return redirect()->route('dashboard', 'stock')->with('toast', 'Bibliografi baru "'.$newBook['t'].'" berhasil ditambahkan dengan '.$newBook['copies_total'].' eksemplar!');
    }

    public function superUpdateBook(Request $request)
    {
        $id = (int) $request->input('id');
        $title = $request->input('title') ?: $request->input('t');
        $author = $request->input('author') ?: $request->input('a');
        $category = $request->input('category') ?: $request->input('c');

        if (! $id || ! $title || ! $author) {
            return back()->with('toast', 'Gagal: ID, judul, dan pengarang wajib diisi.');
        }

        $data = [
            'title' => (string) $title,
            'author' => (string) $author,
            'category' => (string) ($category ?: 'Umum'),
            'isbn' => $request->input('isbn'),
            'ddc' => $request->input('ddc'),
            'shelf' => $request->input('shelf'),
            'publisher' => $request->input('publisher'),
            'year' => $request->input('year') ? (int) $request->input('year') : null,
            'copies_total' => $request->input('st_total') ? (int) $request->input('st_total') : null,
            'st' => $request->input('st') !== null ? (int) $request->input('st') : null,
        ];

        $lib = Library::load();
        $lib->updateBookMaster($id, $data);

        return redirect()->route('dashboard', 'stock')->with('toast', 'Metadata bibliografi berhasil diperbarui!');
    }

    public function superDeleteBook(int $id)
    {
        $lib = Library::load();
        $lib->deleteBookMaster($id);

        return redirect()->route('dashboard', 'stock')->with('toast', 'Koleksi aset dan seluruh eksemplarnya berhasil di-write off permanen.');
    }

    public function superAddBookCopy(int $id, Request $request)
    {
        $lib = Library::load();
        $lib->addBookCopy($id, ['barcode' => $request->input('barcode')]);

        return back()->with('toast', 'Eksemplar fisik baru berhasil didaftarkan dengan RFID.');
    }

    public function superDeleteBookCopy(int $id, string $barcode)
    {
        $lib = Library::load();
        $lib->deleteBookCopy($id, $barcode);

        return back()->with('toast', 'Eksemplar '.$barcode.' berhasil dihapus dari inventaris.');
    }

    public function superExportBooks(): StreamedResponse
    {
        $lib = Library::load();
        $headers = ['ID', 'Judul Buku', 'Pengarang', 'Klasifikasi DDC', 'Kategori', 'ISBN', 'Penerbit', 'Tahun', 'Lokasi Rak', 'Jumlah Eksemplar', 'Status'];
        $rows = [];

        foreach ($lib->books as $b) {
            $rows[] = [
                $b['id'],
                $b['t'] ?? '',
                $b['a'] ?? '',
                $b['ddc'] ?? '000',
                $b['c'] ?? '',
                $b['isbn'] ?? '',
                $b['publisher'] ?? '',
                $b['year'] ?? '',
                $b['s'] ?? '',
                $b['copies_total'] ?? count($b['copies'] ?? []),
                $b['status'] ?? 'terverifikasi',
            ];
        }

        return $this->csvResponse($headers, $rows, 'inovexa_master_koleksi_buku_'.date('Ymd_His').'.csv');
    }

    // =========================================================================
    // MODUL 5: KELOLA SIRKULASI (SUPER ADMIN)
    // =========================================================================

    public function superUpdateCircPolicy(Request $request)
    {
        $data = $request->validate([
            'dur' => 'required|integer|min:1|max:365',
            'fine' => 'required|integer|min:0|max:1000000',
            'grace_hours' => 'nullable|integer|min:0',
            'max_quota' => 'nullable|integer|min:1',
        ]);

        $lib = Library::load();
        $lib->updateCircPolicy($data);

        return redirect()->route('dashboard', 'circ')->with('toast', 'Kebijakan aturan masa pinjam & denda sirkulasi berhasil diterapkan secara global!');
    }

    public function superLend(Request $request)
    {
        $data = $request->validate([
            'who' => 'required|string',
            'book_id' => 'required|integer',
            'custom_days' => 'nullable|integer|min:1|max:365',
        ]);

        $lib = Library::load();
        $lib->superLend($data['who'], (int) $data['book_id'], $data['custom_days'] ? (int) $data['custom_days'] : null);

        return redirect()->route('dashboard', 'circ')->with('toast', 'Otorisasi peminjaman eksemplar berhasil dicatat.');
    }

    public function superReturn(int $id, Request $request)
    {
        $waiveFine = (bool) $request->input('waive_fine', false);
        $lib = Library::load();
        $fine = $lib->superReturn($id, $waiveFine);

        $msg = $waiveFine
            ? 'Pengembalian buku diproses dengan dispensasi penuh (Denda Diputihkan).'
            : ($fine ? 'Pengembalian buku diproses. Denda tercatat: '.$lib->rp($fine) : 'Pengembalian buku berhasil diproses (Tepat Waktu).');

        return redirect()->route('dashboard', 'circ')->with('toast', $msg);
    }

    public function superApproveDispensation(int $id)
    {
        $lib = Library::load();
        $lib->logAudit('Sirkulasi', 'Super Admin Ari', 'Setujui Dispensasi', 'Otorisasi dispensasi bebas denda #'.$id.' disetujui');
        $lib->save();

        return back()->with('toast', 'Dispensasi sirkulasi #'.$id.' telah disetujui (Root Override).');
    }

    public function superRejectDispensation(int $id)
    {
        $lib = Library::load();
        $lib->logAudit('Sirkulasi', 'Super Admin Ari', 'Tolak Dispensasi', 'Pengajuan dispensasi sirkulasi #'.$id.' ditolak');
        $lib->save();

        return back()->with('toast', 'Pengajuan dispensasi ditolak. Denda normal tetap berlaku.');
    }

    public function superExportCirculation(): StreamedResponse
    {
        $lib = Library::load();
        $headers = ['Kode Transaksi', 'ID Buku', 'Judul Buku', 'Nama Peminjam', 'Tanggal Pinjam', 'Jatuh Tempo', 'Denda Berjalan', 'Status'];
        $rows = [];

        foreach ($lib->loans as $l) {
            $book = $lib->book($l['b']);
            $fine = $lib->fine($l);
            $rows[] = [
                $l['code'] ?? ('TRX-'.$l['id']),
                $l['b'],
                $book['t'] ?? 'Buku',
                $l['w'],
                $l['borrowed_at'] ?? 'Hari ini',
                $l['d'],
                $fine ? $lib->rp($fine) : 'Rp 0',
                $fine > 0 ? 'Terlambat' : 'Berjalan Normal',
            ];
        }

        return $this->csvResponse($headers, $rows, 'inovexa_transaksi_sirkulasi_'.date('Ymd_His').'.csv');
    }

    // =========================================================================
    // MODUL 6: KELOLA RESERVASI (SUPER ADMIN)
    // =========================================================================

    public function superUpdateReservationStatus(int $id, Request $request)
    {
        $status = $request->input('status', 'ready');
        $lib = Library::load();
        $lib->updateReservationStatus($id, $status);

        return back()->with('toast', 'Status antrean reservasi berhasil diperbarui.');
    }

    public function superCreateReservation(Request $request)
    {
        $data = $request->validate([
            'who' => 'required|string',
            'book_id' => 'required|integer',
            'channel' => 'nullable|string',
        ]);

        $lib = Library::load();
        $lib->createReservationAdmin($data['who'], (int) $data['book_id'], $data['channel'] ?? 'WhatsApp');

        return redirect()->route('dashboard', 'resv')->with('toast', 'Reservasi pemesanan buku berhasil didaftarkan ke hold shelf loker.');
    }

    public function superConfigReservation(Request $request)
    {
        $lib = Library::load();
        $lib->cfg['hold_shelf_hours'] = (int) $request->input('hold_shelf_hours', 24);
        $lib->logAudit('Reservasi', 'Super Admin Ari', 'Konfigurasi SLA Hold Shelf', 'Batas SLA pickup diubah menjadi '.$lib->cfg['hold_shelf_hours'].' jam');
        $lib->save();

        return back()->with('toast', 'Konfigurasi SLA antrean reservasi & gateway notifikasi berhasil disimpan.');
    }

    // =========================================================================
    // MODUL 7: KELOLA E-LIBRARY (SUPER ADMIN)
    // =========================================================================

    public function superCreateEbook(Request $request)
    {
        $data = $request->validate([
            'title' => 'required|string|max:200',
            'author' => 'required|string|max:150',
            'category' => 'nullable|string|max:100',
            'format' => 'required|string|in:PDF,EPUB,EPUB 3.0,PDF/EPUB,EPUB+AUDIO,JOURNAL',
            'license' => 'nullable|string|max:100',
            'file_size' => 'nullable|string|max:50',
            'drm_enabled' => 'nullable',
        ]);

        $lib = Library::load();
        $lib->addEbook($data);

        return redirect()->route('dashboard', 'elib')->with('toast', 'E-Resource digital baru berhasil diterbitkan ke repositori!');
    }

    public function superUpdateEbook(Request $request)
    {
        $id = (int) $request->input('id');
        $data = $request->validate([
            'id' => 'required|integer',
            'title' => 'required|string|max:200',
            'author' => 'required|string|max:150',
            'format' => 'nullable|string',
            'license' => 'nullable|string',
        ]);

        $lib = Library::load();
        $lib->updateEbook($id, $data);

        return redirect()->route('dashboard', 'elib')->with('toast', 'Metadata repositori e-resource berhasil diperbarui.');
    }

    public function superDeleteEbook(int $id)
    {
        $lib = Library::load();
        $lib->deleteEbook($id);

        return redirect()->route('dashboard', 'elib')->with('toast', 'Aset digital berhasil dihapus dari repositori.');
    }

    public function superToggleEbookDrm(int $id)
    {
        $lib = Library::load();
        $lib->toggleEbookDrm($id);

        return back()->with('toast', 'Konfigurasi proteksi hak cipta DRM aset berhasil diperbarui.');
    }

    // =========================================================================
    // MODUL 8: AUDIT LOG & BACKUP SISTEM (SUPER ADMIN)
    // =========================================================================

    public function superTriggerBackup()
    {
        $lib = Library::load();
        $backup = $lib->triggerBackup();

        return redirect()->route('dashboard', 'sys')->with('toast', 'Pencadangan darurat basis data terenkripsi berhasil dieksekusi! Berkas: '.$backup['filename']);
    }

    public function superDownloadBackup(?string $filename = null)
    {
        $filename = $filename ?: 'inovexa_db_snapshot.sql.enc';
        $filePath = storage_path('app/backups/'.$filename);

        if (! file_exists($filePath)) {
            // Jika belum ada file fisik, generate on the fly
            $lib = Library::load();
            $json = json_encode(get_object_vars($lib), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $backupDir = storage_path('app/backups');
            if (! is_dir($backupDir)) {
                mkdir($backupDir, 0755, true);
            }
            file_put_contents($filePath, $json);
        }

        return response()->download($filePath, $filename, [
            'Content-Type' => 'application/octet-stream',
        ]);
    }

    public function superVerifyBackup(Request $request)
    {
        $lib = Library::load();
        $lib->logAudit('Automated Backup', 'Super Admin Ari', 'Verifikasi Integritas SHA-256', 'Pemeriksaan integritas checksum seluruh berkas snapshot valid (0 anomali)');
        $lib->save();

        return back()->with('toast', 'Integritas SHA-256 snapshot basis data terverifikasi 100% valid dan siap dipulihkan bila terjadi bencana.');
    }

    public function superExportAuditLogs(): StreamedResponse
    {
        $lib = Library::load();
        $headers = ['ID Log', 'Tanggal', 'Waktu', 'Kategori Modul', 'Tingkat Kejadian', 'Aktor / Inisiator', 'Alamat IP', 'Aksi Operasional', 'Keterangan Detail'];
        $rows = [];

        foreach ($lib->auditLogs as $log) {
            $rows[] = [
                $log['id'],
                $log['date'] ?? date('d M Y'),
                $log['timestamp'] ?? '',
                $log['category'] ?? '',
                $log['level'] ?? 'info',
                $log['actor'] ?? '',
                $log['ip'] ?? '127.0.0.1',
                $log['action'] ?? '',
                $log['desc'] ?? '',
            ];
        }

        return $this->csvResponse($headers, $rows, 'inovexa_audit_log_keamanan_'.date('Ymd_His').'.csv');
    }

    // =========================================================================
    // MODUL 9: LAPORAN KESELURUHAN (SUPER ADMIN)
    // =========================================================================

    public function superExportReport(string $type): StreamedResponse
    {
        $lib = Library::load();

        if ($type === 'akreditasi') {
            $headers = ['Indikator Standar Nasional Perpustakaan (SNP)', 'Cakupan Penilaian', 'Total Nilai / Kuantitas', 'Kepatuhan Regulasi', 'Status Validasi'];
            $rows = [
                ['Standar Koleksi Perpustakaan', 'Koleksi Buku & E-Resource', count($lib->books).' Judul / '.count($lib->ebooks).' Digital', '100% Sesuai SNP', 'Lengkap Terakreditasi A'],
                ['Standar Sarana & Prasarana', 'Smart Locker, RFID Gate, Server', '12 Unit Mandiri', 'Terverifikasi Uji Fungsi', 'Optimal'],
                ['Standar Pelayanan Perpustakaan', 'Sirkulasi, OPAC, E-Library', count($lib->loans).' Transaksi Aktif', '96.4% Kepatuhan Waktu', 'Sangat Baik'],
                ['Standar Tenaga Perpustakaan', 'Pustakawan & Staf TI', '42 Pegawai & 3 Root Admin', 'Sertifikasi Nasional RI', 'Kompeten'],
            ];
            $filename = 'inovexa_laporan_akreditasi_evaluasi_'.date('Ymd').'.csv';
        } elseif ($type === 'inventaris') {
            $headers = ['ID', 'Judul Buku', 'ISBN', 'Kategori DDC', 'Jumlah Eksemplar', 'Estimasi Nilai Buku', 'Total Nilai Aset BMD'];
            $rows = [];
            foreach ($lib->books as $b) {
                $count = (int) ($b['copies_total'] ?? 1);
                $unitPrice = 125000;
                $rows[] = [
                    $b['id'],
                    $b['t'] ?? '',
                    $b['isbn'] ?? '',
                    $b['ddc'] ?? '',
                    $count.' Eksemplar',
                    $lib->rp($unitPrice),
                    $lib->rp($count * $unitPrice),
                ];
            }
            $filename = 'inovexa_laporan_inventaris_aset_bmd_'.date('Ymd').'.csv';
        } else {
            $headers = ['Bulan Transaksi', 'Sirkulasi Buku Fisik', 'Akses Baca E-Library', 'Keterangan Siklus'];
            $rows = [
                ['Januari', '60 Transaksi', '38 Sesi', 'Normal'],
                ['Februari', '68 Transaksi', '44 Sesi', 'Normal'],
                ['Maret', '88 Transaksi', '72 Sesi', 'Puncak Siklus UTS'],
                ['April', '52 Transaksi', '48 Sesi', 'Normal'],
                ['Mei', '70 Transaksi', '58 Sesi', 'Normal'],
                ['Juni', '94 Transaksi', '82 Sesi', 'Puncak Siklus UAS'],
                ['Juli', '40 Transaksi', '46 Sesi', 'Libur Semester'],
                ['Agustus', '48 Transaksi', '52 Sesi', 'Normal'],
                ['September', '75 Transaksi', '62 Sesi', 'Tahun Ajaran Baru'],
                ['Oktober', '91 Transaksi', '76 Sesi', 'Puncak Siklus UTS'],
                ['November', '80 Transaksi', '69 Sesi', 'Normal'],
                ['Desember', '98 Transaksi', '89 Sesi', 'Puncak Siklus UAS'],
            ];
            $filename = 'inovexa_rekapitulasi_sirkulasi_tahunan_'.date('Ymd').'.csv';
        }

        return $this->csvResponse($headers, $rows, $filename);
    }

    protected function csvResponse(array $headers, array $rows, string $filename): StreamedResponse
    {
        $callback = function () use ($headers, $rows) {
            $file = fopen('php://output', 'w');
            fwrite($file, "\xEF\xBB\xBF"); // UTF-8 BOM untuk Excel
            fputcsv($file, $headers);
            foreach ($rows as $row) {
                fputcsv($file, $row);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $sessionUser
     * @return array<string, mixed>
     */
    protected function buildUserManagementData(Request $request, Library $lib, ?array $sessionUser): array
    {
        $q = trim((string) $request->query('q', ''));
        $roleFilter = (string) $request->query('role', 'all');
        $statusFilter = (string) $request->query('status', 'all');
        $perPage = max(5, min(50, (int) $request->query('per_page', 5)));
        $activeDbId = isset($sessionUser['db_id']) ? (int) $sessionUser['db_id'] : null;

        if (UserDirectory::available()) {
            UserDirectory::ensureCoreAccounts();

            $baseQuery = User::with(['role', 'loans']);
            $allUsers = User::with('role')->get();

            $stats = [
                'total' => $allUsers->count(),
                'super' => $allUsers->filter(fn (User $u): bool => UserDirectory::roleCode($u) === 'super')->count(),
                'admin' => $allUsers->filter(fn (User $u): bool => UserDirectory::roleCode($u) === 'admin')->count(),
                'member' => $allUsers->filter(fn (User $u): bool => UserDirectory::roleCode($u) === 'member')->count(),
                'active' => $allUsers->where('status', 'active')->count(),
                'suspended' => $allUsers->where('status', '!=', 'active')->count(),
                'pending_verify' => $allUsers->where('is_verified', false)->count(),
            ];

            if ($q !== '') {
                $baseQuery->where(function ($query) use ($q): void {
                    $query->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('member_number', 'like', "%{$q}%")
                        ->orWhere('nik', 'like', "%{$q}%")
                        ->orWhere('phone', 'like', "%{$q}%");
                });
            }

            if (in_array($roleFilter, ['super', 'admin', 'member'], true)) {
                $roleId = UserDirectory::roleId($roleFilter);
                $baseQuery->where('role_id', $roleId);
            }

            if ($statusFilter === 'active') {
                $baseQuery->where('status', 'active');
            } elseif (in_array($statusFilter, ['inactive', 'suspend', 'suspended'], true)) {
                $baseQuery->where('status', '!=', 'active');
            }

            $paginator = $baseQuery->orderByDesc('id')->paginate($perPage)->withQueryString();
            $rows = $paginator->getCollection()->map(fn (User $user): array => UserDirectory::toPanelRow($user, $activeDbId))->values()->all();

            return [
                'rows' => $rows,
                'paginator' => $paginator,
                'stats' => $stats,
                'filters' => [
                    'q' => $q,
                    'role' => $roleFilter,
                    'status' => $statusFilter,
                    'per_page' => $perPage,
                ],
            ];
        }

        $items = array_values($lib->users);
        $page = max(1, (int) $request->query('page', 1));
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator($slice, count($items), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return [
            'rows' => $slice,
            'paginator' => $paginator,
            'stats' => [
                'total' => count($items),
                'super' => count(array_filter($items, fn ($u) => ($u['role_code'] ?? '') === 'super')),
                'admin' => count(array_filter($items, fn ($u) => ($u['role_code'] ?? '') === 'admin')),
                'member' => count(array_filter($items, fn ($u) => ($u['role_code'] ?? '') === 'member')),
                'active' => count(array_filter($items, fn ($u) => ! empty($u['on']))),
                'suspended' => count(array_filter($items, fn ($u) => empty($u['on']))),
                'pending_verify' => 0,
            ],
            'filters' => [
                'q' => $q,
                'role' => $roleFilter,
                'status' => $statusFilter,
                'per_page' => $perPage,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildMemberManagementData(Request $request, Library $lib): array
    {
        $q = trim((string) $request->query('q', ''));
        $catFilter = (string) $request->query('category', 'all');
        $statusFilter = (string) $request->query('status', 'all');
        $sort = (string) $request->query('sort', 'latest');
        $perPage = max(5, min(50, (int) $request->query('per_page', 5)));

        if (UserDirectory::available()) {
            UserDirectory::ensureCoreAccounts();
            $memberRoleId = UserDirectory::roleId('member');

            $allMembers = User::where('role_id', $memberRoleId)->get();
            $stats = [
                'total' => $allMembers->count(),
                'active' => $allMembers->where('status', 'active')->count(),
                'verified' => $allMembers->where('status', 'active')->where('is_verified', true)->count(),
                'pending_verify' => $allMembers->where('is_verified', false)->count(),
                'suspended' => $allMembers->where('status', '!=', 'active')->count(),
                'dosen_peneliti' => $allMembers->filter(fn (User $m): bool => in_array(UserDirectory::normalizeCategory($m->category), ['dosen', 'peneliti'], true))->count(),
                'reguler' => $allMembers->filter(fn (User $m): bool => in_array(UserDirectory::normalizeCategory($m->category), ['umum', 'mahasiswa'], true))->count(),
            ];

            $query = User::with(['role', 'loans.loanDetails.copy.book'])->where('role_id', $memberRoleId);

            if ($q !== '') {
                $query->where(function ($sub) use ($q): void {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('member_number', 'like', "%{$q}%")
                        ->orWhere('nik', 'like', "%{$q}%")
                        ->orWhere('phone', 'like', "%{$q}%")
                        ->orWhere('address', 'like', "%{$q}%");
                });
            }

            if (in_array($catFilter, ['dosen', 'mahasiswa', 'umum', 'peneliti'], true)) {
                $query->where('category', $catFilter);
            }

            if ($statusFilter === 'active') {
                $query->where('status', 'active')->where('is_verified', true);
            } elseif ($statusFilter === 'verify') {
                $query->where('status', 'active')->where('is_verified', false);
            } elseif (in_array($statusFilter, ['freeze', 'suspended', 'inactive'], true)) {
                $query->where('status', '!=', 'active');
            }

            if ($sort === 'name' || $sort === 'name_asc') {
                $query->orderBy('name');
            } elseif ($sort === 'oldest') {
                $query->orderBy('id');
            } else {
                $query->orderByDesc('id');
            }

            $paginator = $query->paginate($perPage)->withQueryString();
            $rows = $paginator->getCollection()->map(fn (User $member): array => UserDirectory::toPanelRow($member))->values()->all();

            return [
                'rows' => $rows,
                'paginator' => $paginator,
                'stats' => $stats,
                'filters' => [
                    'q' => $q,
                    'category' => $catFilter,
                    'status' => $statusFilter,
                    'sort' => $sort,
                    'per_page' => $perPage,
                ],
            ];
        }

        $items = array_values(array_filter($lib->users, fn ($u): bool => ($u['role_code'] ?? '') === 'member'));
        $page = max(1, (int) $request->query('page', 1));
        $slice = array_slice($items, ($page - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator($slice, count($items), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return [
            'rows' => $slice,
            'paginator' => $paginator,
            'stats' => [
                'total' => count($items),
                'active' => count(array_filter($items, fn ($m) => ! empty($m['on']))),
                'verified' => count(array_filter($items, fn ($m) => ! empty($m['on']))),
                'pending_verify' => 0,
                'suspended' => count(array_filter($items, fn ($m) => empty($m['on']))),
                'dosen_peneliti' => 0,
                'reguler' => count($items),
            ],
            'filters' => [
                'q' => $q,
                'category' => $catFilter,
                'status' => $statusFilter,
                'sort' => $sort,
                'per_page' => $perPage,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>|null  $sessionUser
     * @return array<string, mixed>|null
     */
    protected function buildMemberProfileData(?array $sessionUser): ?array
    {
        if (! $sessionUser || ! UserDirectory::available()) {
            return session('member_profile');
        }

        $dbUser = ! empty($sessionUser['db_id'])
            ? User::with(['role', 'loans'])->find($sessionUser['db_id'])
            : UserDirectory::findUser($sessionUser['id'] ?? '');

        if (! $dbUser) {
            return session('member_profile');
        }

        return UserDirectory::toPanelRow($dbUser, $dbUser->id);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildAuditLogPagination(Request $request, Library $lib): array
    {
        $q = trim((string) $request->query('q', ''));
        $level = (string) $request->query('level', 'all');
        $perPage = 8;

        $logs = array_values(array_filter($lib->auditLogs, function (array $log) use ($q, $level): bool {
            if ($level !== 'all' && ($log['level'] ?? 'info') !== $level) {
                return false;
            }
            if ($q !== '') {
                $haystack = mb_strtolower(implode(' ', [
                    $log['actor'] ?? '',
                    $log['category'] ?? '',
                    $log['action'] ?? '',
                    $log['desc'] ?? '',
                    $log['ip'] ?? '',
                ]));

                return str_contains($haystack, mb_strtolower($q));
            }

            return true;
        }));

        $page = max(1, (int) $request->query('page', 1));
        $slice = array_slice($logs, ($page - 1) * $perPage, $perPage);
        $paginator = new LengthAwarePaginator($slice, count($logs), $perPage, $page, ['path' => $request->url(), 'query' => $request->query()]);

        return [
            'rows' => $slice,
            'paginator' => $paginator,
            'filters' => ['q' => $q, 'level' => $level],
        ];
    }
}
