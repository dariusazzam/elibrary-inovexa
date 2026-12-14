<?php

namespace App\Http\Controllers;

use App\Support\Library;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function index(Request $request)
    {
        $lib = Library::load();
        $q = trim((string) $request->query('q', ''));
        $topic = (string) $request->query('topic', '');

        if ($request->boolean('all')) {
            return redirect()->route('catalog', array_filter(['q' => $q, 'topic' => $topic]));
        }

        $filteredBooks = $lib->filter($q, $topic);
        $totalMatchingBooks = count($filteredBooks);
        $books = array_slice($filteredBooks, 0, 3);

        return view('home', compact('lib', 'books', 'q', 'topic', 'totalMatchingBooks'));
    }

    public function catalog(Request $request)
    {
        $lib = Library::load();
        $q = trim((string) $request->query('q', ''));
        $topic = (string) $request->query('topic', '');
        $books = $lib->filter($q, $topic);

        return view('catalog', compact('lib', 'books', 'q', 'topic'));
    }

    public function reserve(int $id)
    {
        $user = session('user');
        $lib = Library::load();

        if (! $user) {
            return redirect()->route('login', 'member')->with('toast', 'Masuk sebagai anggota untuk reservasi');
        }
        if ($user['role'] !== 'member') {
            return back()->with('toast', 'Reservasi hanya untuk akun anggota');
        }

        $book = $lib->book($id);
        abort_unless($book, 404);

        if ($lib->hasReservation($id, $user['n'])) {
            return back()->with('toast', 'Buku sudah ada di daftar reservasi Anda');
        }

        if ($lib->memberFineTotal($user['n']) > 0) {
            return back()->with('toast', 'Reservasi ditolak: Anda masih memiliki denda tertunggak yang belum dibayar.');
        }

        if ($lib->availableCopies($book) > 0) {
            return back()->with('toast', 'Buku masih tersedia di rak. Silakan pinjam langsung tanpa reservasi.');
        }

        $lib->resv[] = [
            'id' => $lib->nextReservationId(),
            'code' => 'RES-'.date('Y').'-'.str_pad((string) rand(10, 9999), 4, '0', STR_PAD_LEFT),
            'b' => $id,
            'w' => $user['n'],
            'd' => now()->addHours(24)->translatedFormat('d M Y, H:i').' WIB',
            'status' => 'waiting',
            'created_at' => now()->translatedFormat('d M Y, H:i'),
        ];
        $lib->save();

        return back()->with('toast', 'Reservasi berhasil — Anda masuk antrean pengambilan buku.');
    }
}
