<?php

namespace App\Http\Requests\Membership;

use Illuminate\Foundation\Http\FormRequest;

/** The game whose packages express a /membership saving ("≈ N free diamonds"); null turns the line off. */
class UpdateMembershipRewardGameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'membership_reward_game_id' => ['present', 'nullable', 'integer', 'exists:games,id'],
        ];
    }
}
