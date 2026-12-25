<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl;

use App\Abstracts\AbstractPanelProvisioning;
use App\DTO\Provisioning\ProvisioningTabDTO;
use App\Exceptions\ExternalApiException;
use App\Models\Provisioning\Service;
use App\Modules\Pterodactyl\DTO\PterodactylServerDTO;
use Illuminate\Http\RedirectResponse;

class PterodactylPanel extends AbstractPanelProvisioning
{
    protected string $uuid = 'pterodactyl';

    protected string $offline = 'offline';

    /**
     * {@inheritDoc}
     */
    public function tabs(Service $service): array
    {
        $tabs = [
            new ProvisioningTabDTO([
                'title' => __('provisioning.connect'),
                'permission' => $this->uuid.'.panel.connect',
                'icon' => '<i class="bi bi-person-badge"></i>',
                'uuid' => 'connect',
                'newwindow' => true,
                'active' => true,
            ]),
            new ProvisioningTabDTO([
                'title' => __('pterodactyl::panel.reinstall'),
                'permission' => $this->uuid.'.panel.reinstall',
                'icon' => '<i class="bi bi-arrow-clockwise"></i>',
                'uuid' => 'reinstall',
                'active' => true,
            ]),
        ];

        return array_values(array_filter($tabs, fn (ProvisioningTabDTO $tab) => self::allows($service, $tab->permission)));
    }

    public static function allows(Service $service, string $permission): bool
    {
        return auth('admin')->check() || (bool) auth('web')->user()?->hasServicePermission($service, $permission);
    }

    /** A customer gets the same answer for a tab that does not exist and for one that was not shared with them. */
    public function getTab(Service $service, string $uuid): ?ProvisioningTabDTO
    {
        $tab = parent::getTab($service, $uuid);
        abort_if($tab === null && ! auth('admin')->check(), 404);

        return $tab;
    }

    public function permissions(): array
    {
        $panel = ['panel' => ucfirst($this->uuid)];

        return [
            $this->uuid.'.panel.connect' => __('pterodactyl::panel.permissions.connect', $panel),
            $this->uuid.'.panel.reinstall' => __('pterodactyl::panel.permissions.reinstall', $panel),
            $this->uuid.'.power' => __('pterodactyl::panel.permissions.power', $panel),
        ];
    }

    public function render(Service $service, array $permissions = [])
    {
        $data = [
            'service' => $service,
            'permissions' => $permissions,
        ];
        try {
            if (! $service->server) {
                \Session::flash('error', __('client.alerts.servernotfound'));

                return '';
            }
            $serverResult = PterodactylServerDTO::getServerFromExternalId($service);
            if (! $serverResult->installed()) {
                \Session::flash('info', __('client.alerts.servernotinstalled'));

                return '';
            }
            if ($serverResult->suspended()) {
                \Session::flash('error', __('client.alerts.service_suspended'));

                return '';
            }
            $data['server'] = $serverResult;
            $data['href'] = $serverResult->getServerUrl($service->server);
            $data['utilization'] = $serverResult->getUtilization($service->server);
        } catch (ExternalApiException $e) {
            logger()->error($e->getMessage());
            if (in_array('*', $permissions)) {
                \Session::flash('error', $e->getMessage());
            } else {
                \Session::flash('error', __('client.alerts.internalerror'));
            }

            return '';
        }
        $data['uuid'] = $this->uuid;
        $data['offline'] = $this->offline;
        return view($service->type.'::panel/index', $data);
    }

    public function renderReinstall(Service $service)
    {
        $data = [
            'service' => $service,
            'permissions' => ['*'],
        ];
        try {
            if (! $service->server) {
                \Session::flash('error', __('client.alerts.servernotfound'));

                return '';
            }
            $serverResult = PterodactylServerDTO::getServerFromExternalId($service);
            if (! $serverResult->installed()) {
                \Session::flash('info', __('client.alerts.servernotinstalled'));

                return '';
            }
            if ($serverResult->suspended()) {
                \Session::flash('error', __('client.alerts.service_suspended'));

                return '';
            }
            $config = \App\Modules\Pterodactyl\Models\PterodactylConfig::where('product_id', $service->product_id)->first();
            $data['server'] = $serverResult;
            $eggs = [];
            if ($config && isset($config->eggs)) {
                $eggsArray = is_array($config->eggs) ? $config->eggs : json_decode($config->eggs, true);
                if (is_array($eggsArray)) {
                    foreach ($eggsArray as $eggNest) {
                        [$eggId, $nestId] = explode(\App\Modules\Pterodactyl\Models\PterodactylConfig::DELIMITER, $eggNest);
                        $server = $service->server;
                        $eggResponse = \App\Modules\Pterodactyl\Http::callApi($server, "nests/$nestId/eggs/$eggId");
                        if ($eggResponse->status() == 200 && isset($eggResponse->toJson()->attributes->name)) {
                            $eggName = $eggResponse->toJson()->attributes->name;
                            $eggs[$eggId] = $eggName;
                        } else {
                            $eggs[$eggId] = $eggId;
                        }
                    }
                }
            }
            $data['eggs'] = $eggs;
        } catch (ExternalApiException $e) {
            logger()->error($e->getMessage());
            if (in_array('*', $permissions)) {
                \Session::flash('error', $e->getMessage());
            } else {
                \Session::flash('error', __('client.alerts.internalerror'));
            }

            return '';
        }
        $data['uuid'] = $this->uuid;
        $data['offline'] = $this->offline;
        return view($service->type.'::panel/reinstall', $data);
    }

    public function renderAdmin(Service $service)
    {
        return $this->render($service, ['*']);
    }

    public function renderConnect(Service $service)
    {
        $serverResult = PterodactylServerDTO::getServerFromExternalId($service);
        $redirect = $serverResult->autologin($service->server);
        return new RedirectResponse($redirect);
    }
}
