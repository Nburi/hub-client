<?php

namespace NothingToDo\HubClient\Auth;

use GuzzleHttp\RequestOptions;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\User;
use NothingToDo\HubClient\Facades\Hub;

/**
 * Socialite driver "nothing-to-do": OpenID Connect against the hub
 * (authorization code + PKCE, profile from /oauth/userinfo over the back channel).
 */
class NothingToDoProvider extends AbstractProvider
{
    protected $scopes = ['openid', 'profile', 'email'];

    protected $scopeSeparator = ' ';

    protected $usesPKCE = true;

    protected function getAuthUrl($state): string
    {
        return $this->buildAuthUrlFromBase(Hub::url('oauth/authorize'), $state);
    }

    protected function getTokenUrl(): string
    {
        return Hub::url('oauth/token');
    }

    protected function getUserByToken($token): array
    {
        $response = $this->getHttpClient()->get(Hub::url('oauth/userinfo'), [
            RequestOptions::HEADERS => [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer '.$token,
            ],
        ]);

        return json_decode((string) $response->getBody(), true);
    }

    /** Keep the id_token: the hub's logout wants it back as id_token_hint (HubClient::logoutUrl()). */
    protected function userInstance(array $response, array $user)
    {
        if (is_string($response['id_token'] ?? null)) {
            $user['id_token'] = $response['id_token'];
        }

        return parent::userInstance($response, $user);
    }

    protected function mapUserToObject(array $user): User
    {
        return (new User)->setRaw($user)->map([
            'id' => (string) $user['sub'],
            'name' => $user['name'] ?? null,
            'email' => $user['email'] ?? null,
            'nickname' => null,
            'avatar' => null,
        ]);
    }
}
