<?php

namespace Tests\Feature;

use App\Support\Library;
use Tests\TestCase;

class LibraryCirculationTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function adminSession(Library $library): array
    {
        return [
            'user' => ['n' => 'Budi Santoso', 'id' => 'admin', 'role' => 'admin'],
            'lib' => get_object_vars($library),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function memberSession(Library $library, string $name = 'Member Test'): array
    {
        return [
            'user' => ['n' => $name, 'id' => 'MBR-001', 'role' => 'member'],
            'lib' => get_object_vars($library),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function booksWithCopies(int $count = 2, string $status = 'Di Rak'): array
    {
        $books = [];

        for ($i = 1; $i <= $count; $i++) {
            $books[] = [
                'id' => $i,
                't' => 'Buku Uji '.$i,
                'a' => 'Penulis',
                'c' => 'Umum',
                's' => 'Rak A',
                'copies_total' => 1,
                'copies' => [['barcode' => 'INV-'.$i, 'status' => $status]],
            ];
        }

        return $books;
    }

    public function test_loan_circulation_flow(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->loans = [];

        $session = $this->adminSession($library);

        $lend = $this->withSession($session)->post(route('lend'), [
            'w' => 'Member Test',
            'b' => 1,
        ]);

        $lend->assertRedirect();
        $lend->assertSessionHas('toast');

        $saved = Library::load();
        $this->assertCount(1, $saved->loans);
        $this->assertSame('Member Test', $saved->loans[0]['w']);
        $this->assertSame(1, $saved->loans[0]['b']);
        $this->assertSame(0, $saved->availableCount(1));

        $return = $this->withSession(array_merge($session, ['lib' => get_object_vars($saved)]))
            ->post(route('return', ['id' => 1]), ['w' => 'Member Test']);

        $return->assertRedirect();
        $return->assertSessionHas('toast');

        $after = Library::load();
        $this->assertCount(0, $after->loans);
        $this->assertSame(1, $after->availableCount(1));
    }

    public function test_cannot_borrow_exceeding_max_books_setting(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(4);
        $library->loans = [];

        for ($i = 1; $i <= 3; $i++) {
            $library->loans[] = [
                'id' => $i,
                'b' => $i,
                'w' => 'Member Test',
                'd' => now()->addDays(7)->toDateString(),
            ];
        }

        $response = $this->withSession($this->adminSession($library))->post(route('lend'), [
            'w' => 'Member Test',
            'b' => 4,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('toast', fn ($message): bool => str_contains((string) $message, 'kuota'));

        $saved = Library::load();
        $this->assertCount(3, $saved->loans);
        $this->assertSame(1, $saved->availableCount(4));
    }

    public function test_reservation_requires_zero_available_copies(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->loans = [];
        $library->resv = [];

        $session = $this->memberSession($library);

        $rejected = $this->withSession($session)->post(route('reserve', ['id' => 1]));
        $rejected->assertRedirect();
        $rejected->assertSessionHas('toast', fn ($message): bool => str_contains((string) $message, 'masih tersedia'));
        $this->assertCount(0, Library::load()->resv);

        $library->books[0]['copies'][0]['status'] = 'Dipinjam';

        $success = $this->withSession(array_merge($session, ['lib' => get_object_vars($library)]))
            ->post(route('reserve', ['id' => 1]));

        $success->assertRedirect();
        $success->assertSessionHas('toast', fn ($message): bool => str_contains((string) $message, 'antrean'));

        $saved = Library::load();
        $this->assertCount(1, $saved->resv);
        $this->assertSame(1, $saved->resv[0]['b']);
        $this->assertSame('Member Test', $saved->resv[0]['w']);
    }

    public function test_changing_copy_count_updates_inventory_and_totals(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);

        $this->assertTrue($library->setCopies(1, 3));
        $this->assertSame(3, $library->copies(1));
        $this->assertCount(3, $library->books[0]['copies']);
        $this->assertSame(3, $library->collection()[0]['copies']);

        $this->assertTrue($library->setCopies(1, 1));
        $this->assertSame(1, $library->copies(1));
        $this->assertCount(1, $library->books[0]['copies']);
    }

    public function test_reservation_rejected_when_member_has_outstanding_fine(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1, 'Dipinjam');
        $library->loans = [[
            'id' => 1,
            'b' => 1,
            'w' => 'Member Test',
            'd' => now()->subDays(5)->toDateString(),
        ]];
        $library->resv = [];

        $response = $this->withSession($this->memberSession($library))->post(route('reserve', ['id' => 1]));

        $response->assertRedirect();
        $response->assertSessionHas('toast', fn ($message): bool => str_contains((string) $message, 'denda'));
        $this->assertCount(0, Library::load()->resv);
    }

    public function test_cancelled_reservation_keeps_history_and_member_sees_status(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->resv = [[
            'id' => 5,
            'code' => 'RES-2026-0005',
            'b' => 1,
            'w' => 'Member Test',
            'd' => now()->addDay()->translatedFormat('d M Y, H:i').' WIB',
            'status' => 'waiting',
        ]];

        $session = $this->memberSession($library);

        $response = $this->withSession($session)->delete(route('reserve.cancel', ['id' => 5]));

        $response->assertRedirect('/dashboard/resv');
        $response->assertSessionHas('toast', 'Reservasi berhasil dibatalkan');

        $saved = Library::load();
        $this->assertCount(1, $saved->resv);
        $this->assertSame('cancelled', $saved->resv[0]['status']);
        $this->assertFalse($saved->hasReservation(1, 'Member Test'));

        $this->withSession(array_merge($session, ['lib' => get_object_vars($saved)]))
            ->get('/dashboard/resv')
            ->assertOk()
            ->assertSee('Dibatalkan');
    }

    public function test_ready_reservation_expires_after_24_hours(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->resv = [[
            'id' => 1,
            'b' => 1,
            'w' => 'Member Test',
            'status' => 'ready',
            'ready_at' => now()->subHours(23)->timestamp,
        ]];

        $this->assertSame(0, $library->expireStaleReservations());
        $this->assertTrue($library->hasReservation(1, 'Member Test'));

        $library->resv[0]['ready_at'] = now()->subHours(25)->timestamp;
        $this->assertSame(1, $library->expireStaleReservations());
        $this->assertSame('expired', $library->resv[0]['status']);
        $this->assertFalse($library->hasReservation(1, 'Member Test'));
    }

    public function test_fulfilling_reservation_marks_it_completed(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->resv = [[
            'id' => 1,
            'b' => 1,
            'w' => 'Member Test',
            'status' => 'waiting',
        ]];

        $this->withSession($this->adminSession($library))->post(route('lend'), [
            'w' => 'Member Test',
            'b' => 1,
        ])->assertRedirect();

        $saved = Library::load();
        $this->assertCount(1, $saved->loans);
        $this->assertSame('completed', $saved->resv[0]['status']);
    }

    public function test_admin_can_lend_by_isbn(): void
    {
        $library = new Library;
        $library->books = [[
            'id' => 7,
            't' => 'Buku ISBN',
            'a' => 'Penulis',
            'c' => 'Umum',
            's' => 'Rak A',
            'isbn' => '978-979-3062-79-2',
            'copies_total' => 1,
            'copies' => [['barcode' => 'INV-7', 'status' => 'Di Rak']],
        ]];

        $response = $this->withSession($this->adminSession($library))->post(route('lend'), [
            'w' => 'Member Test',
            'isbn' => '9789793062792',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('toast');

        $saved = Library::load();
        $this->assertCount(1, $saved->loans);
        $this->assertSame(7, $saved->loans[0]['b']);
    }

    public function test_inventory_code_update_rejects_duplicates_and_updates_copy(): void
    {
        $library = new Library;
        $library->books = [
            [
                'id' => 1,
                't' => 'Buku A',
                'a' => 'X',
                'c' => 'Umum',
                's' => 'Rak A',
                'copies_total' => 2,
                'copies' => [
                    ['barcode' => 'INV-A1', 'status' => 'Di Rak'],
                    ['barcode' => 'INV-A2', 'status' => 'Di Rak'],
                ],
            ],
            [
                'id' => 2,
                't' => 'Buku B',
                'a' => 'Y',
                'c' => 'Umum',
                's' => 'Rak B',
                'copies_total' => 1,
                'copies' => [['barcode' => 'INV-B1', 'status' => 'Di Rak']],
            ],
        ];

        $duplicate = $library->updateInventoryCode(1, 'INV-A1', 'INV-B1');
        $this->assertFalse($duplicate['ok']);

        $updated = $library->updateInventoryCode(1, 'INV-A1', 'INV-A9');
        $this->assertTrue($updated['ok']);
        $this->assertSame('INV-A9', $library->books[0]['copies'][0]['barcode']);
    }

    public function test_lost_book_return_records_replacement(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->books[0]['copies'][0]['status'] = 'Dipinjam';
        $library->loans = [[
            'id' => 1,
            'b' => 1,
            'w' => 'Member Test',
            'd' => now()->subDays(2)->toDateString(),
        ]];
        $library->fineRecords = [];

        $response = $this->withSession($this->adminSession($library))->post(route('circ.kiosk'), [
            'action' => 'return',
            'w' => 'Member Test',
            'b' => 1,
            'condition' => 'hilang',
            'replacement_code' => 'INV-REPLACEMENT',
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('toast');

        $saved = Library::load();
        $this->assertCount(0, $saved->loans);
        $this->assertNotEmpty($saved->fineRecords);

        $record = end($saved->fineRecords);
        $this->assertSame('hilang', $record['condition']);
        $this->assertSame('INV-REPLACEMENT', $record['replacement_code']);
        $this->assertSame(100000, $record['damage_fine']);
    }

    public function test_partial_fine_payment_records_remaining(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);
        $library->books[0]['copies'][0]['status'] = 'Dipinjam';
        $library->loans = [[
            'id' => 1,
            'b' => 1,
            'w' => 'Member Test',
            'd' => now()->subDays(3)->toDateString(),
        ]];
        $library->fineRecords = [];
        $library->paidFines = [];
        $library->partialPayments = [];

        $this->withSession($this->adminSession($library))->post(route('circ.kiosk'), [
            'action' => 'return',
            'w' => 'Member Test',
            'b' => 1,
            'condition' => 'baik',
            'paid' => 1000,
        ])->assertRedirect();

        $saved = Library::load();
        $this->assertCount(0, $saved->loans);
        $this->assertSame(1000, $saved->partialPaidAmount(1, 'Member Test'));
        $this->assertFalse($saved->isFinePaid(1, 'Member Test'));

        $settled = $saved->payFine(1, 'Member Test', 3000, 5000);

        $this->assertTrue($settled['ok']);
        $this->assertSame(0, $settled['remaining']);
        $this->assertTrue($saved->isFinePaid(1, 'Member Test'));
    }

    public function test_admin_circulation_panels_render(): void
    {
        $library = new Library;
        $library->books = $this->booksWithCopies(1);

        foreach (['circ_return', 'fines', 'stock', 'resv'] as $menu) {
            $this->withSession($this->adminSession($library))
                ->get('/dashboard/'.$menu)
                ->assertOk();
        }
    }

    public function test_add_book_persists_details_and_copies(): void
    {
        $library = new Library;
        $library->books = [];

        $response = $this->withSession($this->adminSession($library))->post(route('stock.add'), [
            't' => 'Buku Baru Lengkap',
            'a' => 'Penulis Baru',
            'c' => 'Teknologi',
            's' => 'Rak T-01',
            'sub' => 'Rekayasa Perangkat Lunak',
            'desc' => 'Deskripsi buku baru.',
            'isbn' => '978-602-0000-11-1',
            'publisher' => 'Penerbit Uji',
            'year' => 2026,
            'copies' => 3,
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('toast');

        $saved = Library::load();
        $book = collect($saved->books)->firstWhere('t', 'Buku Baru Lengkap');

        $this->assertNotNull($book);
        $this->assertSame('Teknologi', $book['c']);
        $this->assertSame('Rekayasa Perangkat Lunak', $book['sub']);
        $this->assertSame('Deskripsi buku baru.', $book['desc']);
        $this->assertSame(3, $book['copies_total']);
        $this->assertCount(3, $book['copies']);
    }
}
