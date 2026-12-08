@props([
    'score' => null,
    'label' => 'Overall CAP Rating',
    'description' => 'Rata-rata dari semua kategori (mirip Excel AVERAGE)',
])

<div class="bg-white dark:bg-gray-800 rounded-lg shadow-sm border border-gray-200 dark:border-gray-700 mb-6">
    <div class="px-4 py-4 sm:px-6 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <div>
            <h3 class="text-lg font-semibold text-gray-900 dark:text-white">{{ $label }}</h3>
            <p class="text-sm text-gray-500 dark:text-gray-400">{{ $description }}</p>
        </div>
        @if($score !== null)
            @php $rating = \App\Enums\CapRating::fromScore($score); @endphp
            <span class="inline-flex items-center px-4 py-2 rounded-full text-lg font-bold {{ $rating->badgeClass() }}" title="{{ $rating->description() }}">
                {{ $rating->label() }} &middot; {{ number_format($score, 2) }}
            </span>
        @else
            <span class="text-gray-400 dark:text-gray-500 text-sm">Belum ada skor</span>
        @endif
    </div>
    @if(isset($slot) && ! $slot->isEmpty())
        <div class="border-t border-gray-200 dark:border-gray-700 px-4 py-3 sm:px-6">
            {{ $slot }}
        </div>
    @endif
</div>
