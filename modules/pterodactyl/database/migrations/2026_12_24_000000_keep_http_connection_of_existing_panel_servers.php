<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2026
 */

use App\Models\Provisioning\Server;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    private const KEY = 'accept_unencrypted_connection';

    private const SET_BY = 'accept_unencrypted_connection_set_by';

    private const MODULE = 'pterodactyl';

    // Servers created before HTTPS became the default on every port keep working: until then, any port but 443 meant HTTP.
    public function up(): void
    {
        Server::withTrashed()->whereIn('type', ['pterodactyl', 'pterobox', 'wisp'])->where('port', '!=', 443)->get()
            ->reject(fn (Server $server) => preg_match('#^https?://#i', $server->hostname) || $server->getMetadata(self::KEY) !== null || $server->getMetadata(self::SET_BY) !== null)
            ->each(function (Server $server) {
                $server->attachMetadata(self::KEY, 'true');
                $server->attachMetadata(self::SET_BY, self::MODULE);
            });
    }

    // Only the settings added by up() are removed, unless they were changed since.
    public function down(): void
    {
        Server::withTrashed()->whereHas('metadata', fn ($query) => $query->where('key', self::SET_BY)->where('value', self::MODULE))->get()
            ->each(function (Server $server) {
                if ($server->getMetadata(self::KEY) === 'true') {
                    $server->detachMetadata(self::KEY);
                }
                $server->detachMetadata(self::SET_BY);
            });
    }
};
