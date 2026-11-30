<?php

namespace App\Http\Controllers;

use App\Support\Tour;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Records that the user saw a page's tour, so it stops opening by itself. Idempotent. */
class TourSeenController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $page = $request->validate(['page' => ['required', 'string', 'max:100']])['page'];
        abort_unless(Tour::exists($page), 422);

        $request->user()->markTourSeen($page);

        return response()->noContent();
    }
}
