{{--
    One pending page on the review screen.
    Rendered both on first display (review.blade.php) and by GET /review/cards when the JS refills the screen.
    The action buttons carry no form: the review screen JS reads data-page-id / data-status and queues the action.
--}}
<div class="card" data-page-id="{{ $item->id }}">
    <div class="meta">
        <div class="pill">{{ $item->feedName }}</div>
        <div class="id">{{ $item->publishedAt->format('Y-m-d') }} (#{{ $item->id }})</div>
    </div>

    {{-- The title is the link to the article (saves a line per card). --}}
    <a
        href="{{ $item->url }}"
        target="_blank"
        rel="noreferrer"
        class="label"
    >
        {!! $item->title !!} ↗
    </a>

    <div class="description">
        {!! $item->description !!}
    </div>

    {{-- Actions: data-label is used in the warning shown if the action fails. --}}
    <div class="actions">
        <button type="button" class="btn secondary" data-status="DISCARDED" data-label="discarded">
            ❌ Discard
        </button>

        <button type="button" class="btn secondary" data-status="TO_READ" data-label="to read">
            👀 To read
        </button>

        <button type="button" class="btn secondary" data-status="TO_SUMMARIZE" data-label="to summarize">
            ✅️ Well...
        </button>
    </div>
</div>
