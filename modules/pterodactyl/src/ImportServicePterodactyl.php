<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl;

use App\DTO\Provisioning\ServiceStateChangeDTO;
use App\Exceptions\ExternalApiException;
use App\Exceptions\ServiceDeliveryException;
use App\Models\Provisioning\Service;
use App\Modules\Pterodactyl\DTO\PterodactylAccountDTO;
use App\Modules\Pterodactyl\DTO\PterodactylServerDTO;

class ImportServicePterodactyl implements \App\Contracts\Provisioning\ImportServiceInterface
{
    /**
     * @throws ExternalApiException
     */
    public function import(Service $service, array $data = []): ServiceStateChangeDTO
    {
        try {
            $server = $service->server;
            if ($server == null) {
                throw new ExternalApiException('No server found');
            }
            $serverId = $data['pterodactylserver_id'];
            $serverData = PterodactylServerDTO::getServerFromId($server, $serverId);
            $user = $this->importAccount($service, $serverData);
            $details = [
                'external_id' => (string) $service->id,
                'name' => $serverData->attributes->name,
                'user' => $user->id,
                'description' => 'Exp: '.$service->expires_at->format('d/m/y'),
            ];
            if ($server->type == 'wisp') {
                unset($details['description']);
            }
            $response = Http::callApi($server, 'servers/'.$serverId.'/details', $details, 'PATCH');
            if ($response->status() != 200) {
                throw new ExternalApiException($response->toJson()->errors[0]->detail);
            }
            // As a delivery does: the server is still known if it loses its external ID on the panel.
            $service->data = ['server_id' => (int) $serverId] + ($service->data ?? []);
            $service->save();

            return new ServiceStateChangeDTO($service, true, 'Service imported successfully');
        } catch (ExternalApiException|ServiceDeliveryException $e) {
            return new ServiceStateChangeDTO($service, false, $e->getMessage());
        }
    }

    /**
     * The panel account that will own the imported server. When the server already belongs to an
     * account with the customer's e-mail address, that account is kept (the staff member chose this
     * server for this customer) and linked to the customer with its external ID. Otherwise the server
     * moves to the customer's own account, found or created with the usual ownership rules.
     */
    private function importAccount(Service $service, PterodactylServerDTO $serverData): PterodactylAccountDTO
    {
        $server = $service->server;
        $customer = $service->customer;
        $owner = Http::callApi($server, PterodactylAccountDTO::ENDPOINT.'/'.(int) $serverData->attributes->user);
        if ($owner->successful()) {
            $account = new PterodactylAccountDTO($owner->toJson()->attributes);
            // never hand a panel administrator account to a customer
            if (empty($owner->toJson()->attributes->root_admin) && strtolower(trim($account->email)) === strtolower(trim($customer->email))) {
                $account->linkToCustomer($customer, $server);

                return $account;
            }
        }

        return PterodactylAccountDTO::getUserAccount($customer, $server, $service);
    }

    public function validate(): array
    {
        return [
            'pterodactylserver_id' => ['required', 'integer'],
        ];
    }

    public function render(Service $service, array $permissions = [])
    {
        if ($service->server_id == null) {
            return 'No server';
        }
        $server = $service->server;
        $servers = PterodactylServerDTO::getAllServers($server);
        $servers = collect($servers)->mapWithKeys(function ($server) {
            return [$server->id => $server->name];
        });

        return view($service->type.'_admin::import', [
            'service' => $service,
            'servers' => $servers,
            'permissions' => $permissions,
        ]);
    }
}
