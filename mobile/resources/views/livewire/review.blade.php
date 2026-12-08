<?php
declare(strict_types=1);
?>

@extends('layouts.app')

@section('title', 'Review')

@section('content')
    <div class="shell">

        {{-- Top bar --}}
        <div class="topbar">
            <div class="title">Review zone</div>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="link">Log out</button>
            </form>
        </div>

        {{-- Errors --}}
        @if (session('error'))
            <div class="alert">{{ session('error') }}</div>
        @endif

        @if (!empty($error))
            <div class="alert">{{ $error }}</div>
        @endif

        {{-- Empty state --}}
        @if (empty($items))
            <div class="empty">
                <div class="empty-title">No pending pages</div>
                <div class="empty-sub">
                    There is nothing to review right now.
                </div>

                <a href="{{ route('review') }}" class="btn secondary" onclick="return lockRefresh(this)">
                    Refresh
                </a>
            </div>

        {{-- Review cards: each card has its own forms, bound to its own page id. --}}
        @else
            @foreach ($items as $item)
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

                    {{-- Actions --}}
                    <div class="actions">
                        <form onsubmit="lockActions(this)" method="POST" action="{{ route('review.discard') }}" class="action">
                            @csrf
                            <input type="hidden" name="id" value="{{ $item->id }}">
                            <button type="submit" class="btn secondary">
                                ❌ Discard
                            </button>
                        </form>

                        <form onsubmit="lockActions(this)" method="POST" action="{{ route('review.manual') }}" class="action">
                            @csrf
                            <input type="hidden" name="id" value="{{ $item->id }}">
                            <button type="submit" class="btn secondary">
                                👀 To read
                            </button>
                        </form>

                        <form onsubmit="lockActions(this)" method="POST" action="{{ route('review.to-summarize') }}" class="action">
                            @csrf
                            <input type="hidden" name="id" value="{{ $item->id }}">
                            <button type="submit" class="btn secondary">
                                ✅️ Well...
                            </button>
                        </form>
                    </div>
                </div>
            @endforeach
        @endif
    </div>

    {{-- JS --}}
    <script>
        /**
         * Called when one action form is submitted.
         * - The card that owns the form shows a spinner on its buttons.
         * - Every action button (both cards) is disabled: the submit reloads the screen,
         *   and a second tap meanwhile would start a concurrent request.
         */
        function lockActions(form) {
            document.querySelectorAll('.card .actions button').forEach(function (button) {
                button.disabled = true;
            });

            form.closest('.card').querySelectorAll('.actions button').forEach(function (button) {
                button.textContent = '⏳';
            });
        }

        /**
         * Called when the empty-state "Refresh" link is tapped.
         * A link can't be disabled: the first tap navigates and marks it locked,
         * any later tap is cancelled (returning false prevents the navigation).
         */
        function lockRefresh(link) {
            if (link.classList.contains('locked')) {
                return false;
            }

            link.classList.add('locked');
            link.setAttribute('aria-disabled', 'true');
            link.textContent = '⏳';

            return true;
        }
    </script>

    {{-- Styles --}}
    <style>
        .shell {
            width: 100%;
            max-width: 520px;
            display: grid;
            gap: 10px;
        }

        .topbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 0 2px;
        }

        .title {
            font-size: 18px;
            font-weight: 800;
        }

        .link {
            background: none;
            border: none;
            font-size: 14px;
            font-weight: 700;
            padding: 8px;
            cursor: pointer;
            color: #111;
        }

        .alert {
            padding: 10px 12px;
            border-radius: 12px;
            background: #fff1f2;
            color: #9f1239;
            font-size: 14px;
        }

        /* Compact card (~175pt high) so three of them fit on a small iPhone (SE 2/3, 7, 8). */
        .card {
            background: #fff;
            border-radius: 16px;
            padding: 12px;
            box-shadow: 0 6px 20px rgba(0,0,0,0.08);
            display: grid;
            gap: 6px;
        }

        .meta {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
        }

        .pill {
            font-size: 12px;
            font-weight: 800;
            background: #f1f5f9;
            padding: 4px 10px;
            border-radius: 999px;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }

        .id {
            font-size: 12px;
            color: #6b7280;
            white-space: nowrap;
        }

        .label {
            font-size: 12px;
            font-weight: 800;
            color: #374151;
            text-decoration: none;
            text-transform: uppercase;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .description {
            font-size: 14px;
            color: #111;
            line-height: 1.4;
            overflow-wrap: anywhere;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        /* Actions row: three equal buttons spanning the card width. */
        .actions {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            padding-top: 2px;
        }

        .action { margin: 0; }

        .btn {
            border: 0;
            border-radius: 12px;
            padding: 9px 6px;
            font-size: 13px;
            font-weight: 700;
            cursor: pointer;
            -webkit-tap-highlight-color: transparent;
        }

        .actions .btn {
            width: 100%;
        }

        .btn:active { transform: scale(0.99); }
        .btn:disabled,
        .btn.locked { opacity: 0.6; }

        .btn.locked { pointer-events: none; }

        /* The empty-state Refresh link is styled as a button. */
        a.btn { text-decoration: none; }

        .secondary { background: #fff; color: #111; border: 1px solid #d7dbe0; }

        .empty {
            background: #fff;
            border-radius: 18px;
            padding: 22px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.08);
            text-align: center;
            display: grid;
            gap: 10px;
        }

        .empty-title {
            font-size: 18px;
            font-weight: 800;
        }

        .empty-sub {
            font-size: 14px;
            color: #666;
            line-height: 1.4;
        }
    </style>
@endsection
