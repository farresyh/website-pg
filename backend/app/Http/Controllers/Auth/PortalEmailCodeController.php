<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Auth\PortalEmailCheck;
use App\Support\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** ADR-159 decision 4: email this sign-in a code, and take it back. Both portal account types. */
class PortalEmailCodeController extends Controller
{
    public function __construct(private readonly PortalEmailCheck $check) {}

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $this->check->send($user, $user->currentAccessToken())) {
            return response()->json(['message' => 'Too many codes were sent. Use the last one, or try again in an hour.'], 429);
        }

        return response()->json(['sent_to' => ContactMask::email($user->email)]);
    }

    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'digits:6']]);

        if (! $this->check->verify($request->user()->currentAccessToken(), $data['code'])) {
            throw ValidationException::withMessages(['code' => ['That code is wrong or has expired.']]);
        }

        return response()->json(['message' => 'Code accepted.']);
    }
}
