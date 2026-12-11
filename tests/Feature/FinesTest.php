<?php

namespace Tests\Feature;

use App\Support\Library;
use Carbon\Carbon;
use Tests\TestCase;

class FinesTest extends TestCase
{
    private function adminSession(Library $library): array
    {
        return [
            'user' => ['n' => 'Budi Santoso', 'id' => 'admin', 'role' => 'admin'],
            'lib' => get_object_vars($library),
        ];
    }

    private function libraryWithLoan(string $due): Library
    {
        $library = new Library;
        $library->books = [[
            'id' => 5,
            't' => 'Buku Contoh',
            'a' => 'Penulis',
            'c' => 'Umum',
            'copies_total' => 1,
            'copies' => [['status' => 'Di Rak']],
        ]];
        $library->loans = [[
            'id' => 1,
            'b' => 5,
            'w' => 'Herdman',
            'd' => $due,
            'borrowed_at' => '01 Nov 2026',
            'fine_waived' => false,
        ]];

        return $library;
    }

    public function test_late_and_damaged_return_records_both_fines(): void
    {
        $library = $this->libraryWithLoan(Carbon::today()->subDays(3)->toDateString());

        $response = $this->withSession($this->adminSession($library))
            ->post('/sirkulasi/5/kembali', ['condition' => 'rusak_ringan']);

        $response->assertRedirect();
        $saved = Library::load();
        $this->assertCount(0, $saved->loans);
        $this->assertCount(1, $saved->fineRecords);
        $this->assertSame(3000, $saved->fineRecords[0]['late_fine']);
        $this->assertSame(25000, $saved->fineRecords[0]['damage_fine']);
        $this->assertSame(28000, $saved->fineRecords[0]['total']);
    }

    public function test_on_time_return_without_damage_has_no_fine(): void
    {
        $library = $this->libraryWithLoan(Carbon::today()->toDateString());

        $response = $this->withSession($this->adminSession($library))
            ->post('/sirkulasi/5/kembali', ['condition' => 'baik']);

        $response->assertRedirect();
        $response->assertSessionHas('toast', 'Buku dikembalikan tepat waktu tanpa denda.');
        $saved = Library::load();
        $this->assertCount(0, $saved->loans);
        $this->assertCount(0, $saved->fineRecords);
    }

    public function test_on_time_but_damaged_book_is_fined(): void
    {
        $library = $this->libraryWithLoan(Carbon::today()->toDateString());

        $this->withSession($this->adminSession($library))
            ->post('/sirkulasi/5/kembali', ['condition' => 'rusak_berat'])
            ->assertRedirect();

        $saved = Library::load();
        $this->assertCount(1, $saved->fineRecords);
        $this->assertSame(0, $saved->fineRecords[0]['late_fine']);
        $this->assertSame(75000, $saved->fineRecords[0]['damage_fine']);
        $this->assertSame(75000, $saved->fineRecords[0]['total']);
    }
}
