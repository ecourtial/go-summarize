<?php

use App\Exceptions\SessionExpiredException;
use App\Services\AuthStore;
use App\Services\BackendClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (AuthStore $store) {
    if ($store->isLoggedIn()) {
        return redirect()->route('review');
    }

    return redirect()->route('login');
});

Route::get('/login', function (AuthStore $store) {
    if ($store->isLoggedIn()) {
        return redirect()->route('review');
    }

    return view('login');
})->name('login');

Route::post('/login', function (Request $request, AuthStore $store) {
    $data = $request->validate([
        'server_url' => ['required', 'url'],
        'email' => ['required', 'email'],
        'password' => ['required', 'string'],
    ]);

    $serverUrl = rtrim($data['server_url'], '/');

    try {
        $client = new BackendClient($serverUrl, null);
        $token = $client->login($data['email'], $data['password']);

        $store->set($serverUrl, $token);

        return redirect()->route('review');
    } catch (Throwable $e) {
        return back()
            ->withInput($request->except('password'))
            ->with('error', 'Login failed: '.$e->getMessage());
    }
})->name('login.post');

// Number of pages shown at once on the review screen: three fit on an iPhone SE (2nd/3rd gen).
// The review screen JS reads it from the view, so this is the only place to change it.
$reviewCardsCount = 3;

/*
 * Turns a failure while talking to the backend into a JSON error for the review screen JS.
 * The message is shown to the user in a toast.
 */
$jsonError = function (Throwable $e): JsonResponse {
    if ($e instanceof SessionExpiredException) {
        return response()->json(['message' => $e->getMessage()], 401);
    }

    if ($e instanceof RequestException && $e->response->status() === 404) {
        return response()->json(['message' => 'This page no longer exists on the server.'], 404);
    }

    if ($e instanceof ConnectionException) {
        return response()->json(['message' => 'Cannot reach server.'], 502);
    }

    return response()->json(['message' => 'Server error ('.$e->getMessage().').'], 502);
};

Route::get('/review', function (AuthStore $store) use ($reviewCardsCount) {
    if (! $store->isLoggedIn()) {
        return redirect()->route('login');
    }

    $client = new BackendClient($store->getServerUrl(), $store->getToken());

    try {
        $items = $client->getPendingItems($reviewCardsCount);
        $errorMessage = null;
    } catch (Throwable $e) {
        $items = [];
        $errorMessage = $e->getMessage();
    }

    return view('review', [
        'items' => $items,
        'error' => $errorMessage,
        'maxCards' => $reviewCardsCount,
    ]);
})->name('review');

/*
 * JSON endpoints used by the review screen JS: actions are queued and sent in the
 * background, and the screen is refilled with new cards without reloading.
 */

// Returns the HTML of up to `limit` new cards, skipping the `exclude` page ids.
Route::get('/review/cards', function (Request $request, AuthStore $store) use ($jsonError, $reviewCardsCount) {
    if (! $store->isLoggedIn()) {
        return response()->json(['message' => 'Session expired. Please sign in again.'], 401);
    }

    $data = $request->validate([
        'limit' => ['required', 'integer', 'min:1', 'max:'.$reviewCardsCount],
        'exclude' => ['array'],
        'exclude.*' => ['integer'],
    ]);

    $client = new BackendClient($store->getServerUrl(), $store->getToken());

    try {
        $items = $client->getPendingItems(
            (int) $data['limit'],
            array_map('intval', $data['exclude'] ?? []),
        );
    } catch (Throwable $e) {
        return $jsonError($e);
    }

    $html = '';
    foreach ($items as $item) {
        $html .= view('partials.review-card', ['item' => $item])->render();
    }

    return response()->json(['html' => $html]);
})->name('review.cards');

// Sends the new status of one page to the backend.
Route::post('/review/pages/{id}/status', function (Request $request, AuthStore $store, string $id) use ($jsonError) {
    if (! $store->isLoggedIn()) {
        return response()->json(['message' => 'Session expired. Please sign in again.'], 401);
    }

    $data = $request->validate([
        'status' => ['required', 'string', 'in:DISCARDED,TO_READ,TO_SUMMARIZE'],
    ]);

    $client = new BackendClient($store->getServerUrl(), $store->getToken());

    try {
        $client->updatePageStatus($id, $data['status']);
    } catch (Throwable $e) {
        return $jsonError($e);
    }

    return response()->noContent();
})->whereNumber('id')->name('review.status');

Route::post('/logout', function (Request $request, AuthStore $store) {
    $store->clear();

    return redirect()->route('login');
})->name('logout');
