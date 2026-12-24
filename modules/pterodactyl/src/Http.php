<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl;

use App\Models\Provisioning\Server;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class Http
{
    public const UNENCRYPTED_CONNECTION_KEY = 'accept_unencrypted_connection';

    public static function callApi(
        ?Server $server = null,
        string $endpoint = '',
        array $data = [],
        string $method = 'GET',
        bool $quit = true,
        string $type = 'application'
    ): PterodactylResponse {
        if ($server == null) {
            $server = Server::whereIn('type', ['pterodactyl', 'wisp'])->first();
            if ($server == null) {
                throw new RuntimeException('No Pterodactyl server found');
            }
        }
        self::warnAboutPlainHttp($server);
        $url = self::baseUrl($server)."/api/$type/".$endpoint;
        try {
            $response = \Illuminate\Support\Facades\Http::withHeaders([
                'Authorization' => 'Bearer '.($type === 'application' ? $server->password : $server->username),
                'Content-Type' => 'application/json',
                'Accept' => 'application/vnd.pterodactyl.v1+json',
            ])->timeout(10)->send($method, $url, ['json' => $data]);

            return new PterodactylResponse($response, $server);
        } catch (\GuzzleHttp\Exception\ClientException $e) {

            $response = $e->getResponse();
            if (! $quit) {
                throw new RuntimeException($response);
            }
        }

        return new PterodactylResponse($response, $server);
    }

    /**
     * HTTPS on the server port, unless the address was entered with its own scheme: it is then the full address of the panel.
     * A server that accepts HTTP is reached at its address without the port, as it was before HTTPS became the default.
     */
    public static function baseUrl(Server $server): string
    {
        $address = rtrim((string) $server->hostname, '/');
        if (preg_match('#^https?://#i', $address)) {
            return $address;
        }
        if (filter_var($server->getMetadata(self::UNENCRYPTED_CONNECTION_KEY), FILTER_VALIDATE_BOOL)) {
            return 'http://'.$address;
        }
        $url = 'https://'.$address;
        if (in_array((int) $server->port, [0, 443], true) || parse_url($url, PHP_URL_PORT)) {
            return $url;
        }

        return preg_replace('#^https://[^/]+#', '$0:'.(int) $server->port, $url);
    }

    public static function usesPlainHttp(Server $server): bool
    {
        return stripos(self::baseUrl($server), 'http://') === 0;
    }

    private static function warnAboutPlainHttp(Server $server): void
    {
        if ($server->exists && self::usesPlainHttp($server) && Cache::add('pterodactyl-http-warning-'.$server->id, true, now()->addDay())) {
            Log::warning('[Pterodactyl] Server #'.$server->id.' is reached over HTTP. Set its HTTPS port, then remove http:// from its address and its "'.self::UNENCRYPTED_CONNECTION_KEY.'" metadata.');
        }
    }
}
