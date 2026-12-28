<?php

namespace App\Actions\Auth;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;

/**
 * The OAuth clients (Claude) a user has connected to the MCP server, and disconnecting one. A client stays connected
 * while it holds an access token that hasn't expired or a refresh token it can trade for a new one.
 */
class ConnectedApps
{
    /**
     * The user's connected clients, most recently authorized first.
     *
     * @return list<array{client_id: string, name: string, authorized_at: CarbonInterface|null}>
     */
    public function for(User $user): array
    {
        return array_values($user->tokens()
            ->with('client')
            ->where('revoked', false)
            ->where(fn (Builder $tokens) => $tokens
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $refreshTokens) => $refreshTokens
                    ->where('revoked', false)
                    ->where('expires_at', '>', now())))
            ->get()
            ->groupBy('client_id')
            ->map(function ($tokens): array {
                /** @var Token $latest */
                $latest = $tokens->sortByDesc('created_at')->first();

                return [
                    'client_id' => (string) $latest->client_id,
                    'name' => (string) ($latest->client->name ?? __('Unknown app')),
                    'authorized_at' => $latest->created_at,
                ];
            })
            ->sortByDesc(fn (array $connection): int => $connection['authorized_at']?->getTimestamp() ?? 0)
            ->all());
    }

    /**
     * Revoke every access and refresh token the client holds for the user, so it has to ask again. Returns how many
     * access tokens there were.
     */
    public function disconnect(User $user, string $clientId): int
    {
        $tokenIds = $user->tokens()->where('client_id', $clientId)->pluck('id')->all();

        if ($tokenIds === []) {
            return 0;
        }

        DB::transaction(function () use ($tokenIds): void {
            Token::query()->whereKey($tokenIds)->update(['revoked' => true]);
            RefreshToken::query()->whereIn('access_token_id', $tokenIds)->update(['revoked' => true]);
        });

        return count($tokenIds);
    }
}
