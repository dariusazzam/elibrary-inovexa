@php
    $tersedia = $lib->availableCopies($b);
    $total = (int) ($b['copies_total'] ?? count($b['copies'] ?? []));
    $dipinjam = $lib->borrowedCopies($b);
    $cover = $covers[$b['id']] ?? '';
@endphp
<article class="catalog-book-card">
    <a class="catalog-book-cover" href="{{ route('elib.read', $b['id']) }}" style="display:block;background-image:url('{{ asset($cover) }}')"><span>{{ $b['c'] }}</span></a>
    <div class="catalog-book-info">
        <span class="catalog-book-category">{{ strtoupper($b['c']) }}</span>
        <h3><a href="{{ route('elib.read', $b['id']) }}" style="color:inherit;text-decoration:none">{{ $b['t'] }}</a></h3>
        <p>{{ $b['a'] }}</p>
        <p class="catalog-book-publisher" style="color:#6b7280;font-size:12px;margin:2px 0">{{ $b['publisher'] ?? '-' }} <span>•</span> Tahun {{ $b['year'] ?? '-' }}</p>
        <small>{{ $b['s'] ?? '-' }} <span>•</span> {{ $b['h'] ?? '-' }} hlm <span>•</span> ISBN {{ $b['isbn'] ?? '-' }}</small>
        <small style="display:block;margin-top:2px;color:#b45309;font-weight:600">Dipinjam {{ $dipinjam }} dari {{ $total }} eksemplar</small>
    </div>
    <div class="catalog-book-footer">
        @if($tersedia > 0)
            <span class="catalog-available">● Tersedia {{ $tersedia }} / {{ $total }}</span>
        @else
            <span class="catalog-available" style="color:#dc2626">● Stok habis</span>
        @endif
        <span style="display:flex;gap:8px;align-items:center">
            @if(($u['role'] ?? null) === 'member' && $tersedia > 0)
                <form method="POST" action="{{ route('loan.self', $b['id']) }}" style="display:inline;margin:0">
                    @csrf
                    <button type="submit" class="catalog-primary-action" style="font-size:11px;padding:6px 12px;border:0;cursor:pointer;display:inline-flex;align-items:center;gap:4px"><x-icon name="book-open"/> Pinjam</button>
                </form>
            @endif
            <a href="{{ route('elib.read', $b['id']) }}">Lihat Buku <b><x-icon name="arrow-right"/></b></a>
        </span>
    </div>
</article>