<?php
declare(strict_types=1);
?>

@extends('layouts.app')

@section('title', 'Review')

@section('content')
    <div class="shell">

        {{-- Top bar --}}
        <div class="topbar">
            <div class="title">
                Review zone
                {{-- Filled by the JS while actions are being sent in the background. --}}
                <span class="saving" id="savingIndicator" hidden></span>
            </div>

            <form method="POST" action="{{ route('logout') }}" onsubmit="return confirmLogout()">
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

        {{-- Review cards (also refilled by the JS through GET /review/cards). --}}
        <div class="cards" id="cards">
            @foreach ($items as $item)
                @include('partials.review-card', ['item' => $item])
            @endforeach
        </div>

        {{-- Empty state: shown by the JS whenever there is no card left. --}}
        <div class="empty" id="emptyState" @if (!empty($items)) hidden @endif>
            <div class="empty-title">No pending pages</div>
            <div class="empty-sub">
                There is nothing to review right now.
            </div>

            <button type="button" class="btn secondary" id="refreshButton">
                Refresh
            </button>
        </div>
    </div>

    {{-- Warnings about failed background actions, at the bottom of the screen. --}}
    <div class="toasts" id="toasts" aria-live="polite"></div>

    {{-- JS --}}
    <script>
        /*
         * Review queue.
         *
         * Tapping an action removes the card at once and queues the action. The queue sends
         * the actions one at a time, in the background (fetch), to POST /review/pages/{id}/status,
         * which forwards them to the backend. The screen never reloads, so the user can keep going.
         *
         * When fewer than MAX_CARDS cards are shown, new ones are fetched from GET /review/cards,
         * excluding the pages on screen and those still queued (the backend still sees them as PENDING).
         *
         * If an action fails, a warning is shown at the bottom, and the page is no longer
         * excluded: it will come back on screen with a later refill.
         *
         * Cards never move: a removed card leaves an empty slot of the same height, which the
         * next new card takes over. All cards have the same height (see .card in the CSS).
         */
        const MAX_CARDS = @json($maxCards);
        const CSRF_TOKEN = @json(csrf_token());
        // Relative URLs: always the same origin as the screen, whatever host the app webview uses.
        const CARDS_URL = @json(route('review.cards', [], false));
        const STATUS_URL = (id) => '/review/pages/' + encodeURIComponent(id) + '/status';
        const TOAST_DURATION_MS = 6000;

        const cardsElement = document.getElementById('cards');
        const emptyStateElement = document.getElementById('emptyState');
        const refreshButton = document.getElementById('refreshButton');
        const savingIndicator = document.getElementById('savingIndicator');
        const toastsElement = document.getElementById('toasts');

        const queue = [];            // Actions not sent yet or being sent: {id, status, label, title}.
        const queuedIds = new Set(); // Their page ids.
        let processingQueue = false;
        let refilling = false;
        let refillRequestedMeanwhile = false;

        function displayedCards() {
            return Array.from(cardsElement.querySelectorAll('.card'));
        }

        function emptySlots() {
            return Array.from(cardsElement.querySelectorAll('.slot'));
        }

        // Replaces a card with an empty slot of the same height, so the other cards stay in place.
        function vacate(card) {
            const slot = document.createElement('div');
            slot.className = 'slot';
            slot.style.height = card.getBoundingClientRect().height + 'px';
            card.replaceWith(slot);
        }

        // Puts a new card in the first empty slot, or at the end if there is none.
        function placeCard(card) {
            const slot = cardsElement.querySelector('.slot');

            if (slot) {
                slot.replaceWith(card);
            } else {
                cardsElement.appendChild(card);
            }
        }

        function cardTitle(card) {
            return card.querySelector('.label').textContent.replace('↗', '').trim();
        }

        // Tap on an action button: remove the card, queue the action, refill the screen.
        cardsElement.addEventListener('click', function (event) {
            const button = event.target.closest('button[data-status]');
            if (!button) {
                return;
            }

            const card = button.closest('.card');
            const id = card.dataset.pageId;

            queue.push({id: id, status: button.dataset.status, label: button.dataset.label, title: cardTitle(card)});
            queuedIds.add(id);
            vacate(card);

            processQueue();
            refill();
            updateScreen(); // After refill(): the empty slots are kept while it is loading.
        });

        refreshButton.addEventListener('click', function () {
            refill();
        });

        async function processQueue() {
            if (processingQueue) {
                return;
            }

            processingQueue = true;

            while (queue.length > 0) {
                const action = queue[0];

                try {
                    const response = await fetch(STATUS_URL(action.id), {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': CSRF_TOKEN,
                        },
                        body: JSON.stringify({status: action.status}),
                    });

                    if (!response.ok) {
                        throw new Error(await errorMessage(response));
                    }
                } catch (error) {
                    showToast('⚠️ “' + action.title + '” was not marked as ' + action.label + ': ' + error.message);
                } finally {
                    queue.shift();
                    queuedIds.delete(action.id); // On failure, the page can come back on screen.
                    updateScreen();
                }

                refill();
            }

            processingQueue = false;
        }

        async function refill() {
            const missing = MAX_CARDS - displayedCards().length;
            if (missing <= 0) {
                return;
            }

            // One refill at a time; run another one afterwards if asked meanwhile.
            if (refilling) {
                refillRequestedMeanwhile = true;
                return;
            }

            refilling = true;
            updateScreen();

            try {
                const params = new URLSearchParams({limit: String(missing)});
                displayedCards().map((card) => card.dataset.pageId)
                    .concat(Array.from(queuedIds))
                    .forEach((id) => params.append('exclude[]', id));

                const response = await fetch(CARDS_URL + '?' + params.toString(), {
                    headers: {'Accept': 'application/json'},
                });

                if (!response.ok) {
                    throw new Error(await errorMessage(response));
                }

                const template = document.createElement('template');
                template.innerHTML = (await response.json()).html;

                // The screen may have changed during the request: re-check before adding each card.
                template.content.querySelectorAll('.card').forEach(function (card) {
                    const id = card.dataset.pageId;
                    const alreadyThere = cardsElement.querySelector('.card[data-page-id="' + CSS.escape(id) + '"]');

                    if (displayedCards().length < MAX_CARDS && !queuedIds.has(id) && !alreadyThere) {
                        placeCard(card);
                    }
                });
            } catch (error) {
                showToast('⚠️ Could not load more pages: ' + error.message);
            } finally {
                refilling = false;

                if (refillRequestedMeanwhile) {
                    refillRequestedMeanwhile = false;
                    refill();
                }

                updateScreen(); // Last, so the empty state does not flash between two refills.
            }
        }

        async function errorMessage(response) {
            if (419 === response.status) {
                return 'the screen expired, please log out and in again.';
            }

            try {
                const data = await response.json();
                if (data && data.message) {
                    return data.message;
                }
            } catch (ignored) {
                // Not JSON.
            }

            return 'error ' + response.status + '.';
        }

        function updateScreen() {
            const hasCards = displayedCards().length > 0;

            // No card left and none on the way: the empty slots give way to the empty state.
            if (!hasCards && !refilling) {
                emptySlots().forEach((slot) => slot.remove());
            }

            emptyStateElement.hidden = hasCards || emptySlots().length > 0;

            // The Refresh button stays locked while new cards are being loaded.
            refreshButton.disabled = refilling;
            refreshButton.textContent = refilling ? '⏳' : 'Refresh';

            savingIndicator.hidden = 0 === queue.length;
            savingIndicator.textContent = '⏳ ' + queue.length;
        }

        function showToast(message) {
            const toast = document.createElement('div');
            toast.className = 'toast';
            toast.setAttribute('role', 'alert');
            toast.textContent = message;

            // Tap to dismiss, or it goes away by itself.
            toast.addEventListener('click', () => toast.remove());
            setTimeout(() => toast.remove(), TOAST_DURATION_MS);

            toastsElement.appendChild(toast);
        }

        // Logging out drops the actions not sent yet: ask first.
        function confirmLogout() {
            if (0 === queue.length) {
                return true;
            }

            return window.confirm(queue.length + ' action(s) are still being saved and will be lost. Log out anyway?');
        }

        updateScreen();
    </script>

    {{-- Styles --}}
    <style>
        /* `hidden` must win over the display rules below (.empty is a grid). */
        [hidden] { display: none !important; }

        .shell {
            width: 100%;
            max-width: 520px;
            display: grid;
            gap: 10px;
        }

        .cards {
            display: grid;
            gap: 10px;
        }

        .cards:empty { display: none; }

        /* Number of actions still being sent, next to the screen title. */
        .saving {
            font-size: 12px;
            font-weight: 700;
            color: #6b7280;
            margin-left: 6px;
        }

        /* Warnings at the bottom of the screen, above the iOS home indicator. */
        .toasts {
            position: fixed;
            left: 12px;
            right: 12px;
            bottom: calc(env(safe-area-inset-bottom) + 12px);
            margin: 0;
            display: grid;
            gap: 8px;
            z-index: 10;
            pointer-events: none;
        }

        .toast {
            pointer-events: auto;
            max-width: 520px;
            margin: 0 auto;
            padding: 10px 12px;
            border-radius: 12px;
            background: #fff7ed;
            color: #9a3412;
            border: 1px solid #fed7aa;
            box-shadow: 0 6px 20px rgba(0,0,0,0.12);
            font-size: 13px;
            line-height: 1.35;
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

        /* Place left by a triaged card until a new one takes it over (height set by the JS). */
        .slot {
            box-sizing: border-box;
            border: 2px dashed #dfe3e8;
            border-radius: 16px;
        }

        /*
         * Compact card (~175pt high) so three of them fit on a small iPhone (SE 2/3, 7, 8).
         * Always the same height, however short the texts are (.label and .description have a
         * fixed height), so replacing a card does not move the others.
         */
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
            line-height: 1.25;
            height: 2.5em; /* 2 lines */
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        .description {
            font-size: 14px;
            color: #111;
            line-height: 1.4;
            height: 2.8em; /* 2 lines */
            overflow-wrap: anywhere;
            display: -webkit-box;
            -webkit-line-clamp: 2;
            -webkit-box-orient: vertical;
            overflow: hidden;
        }

        /* Feed HTML (e.g. <p>): its margins would push the text out of the fixed height. */
        .description * { margin: 0; }

        /* Actions row: three equal buttons spanning the card width. */
        .actions {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 8px;
            padding-top: 2px;
        }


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
        .btn:disabled { opacity: 0.6; }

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
