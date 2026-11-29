<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;

/** School users go to the portal, everyone else to the staff app. */
class LoginResponse implements LoginResponseContract
{
    public function toResponse($request): RedirectResponse
    {
        return redirect()->intended($request->user()->isSchoolScoped() ? route('portal.dashboard') : route('app.dashboard'));
    }
}
