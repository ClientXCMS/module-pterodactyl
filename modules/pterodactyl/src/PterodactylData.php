<?php

/*
 * This file is part of the CLIENTXCMS project.
 * This file is the property of the CLIENTXCMS association. Any unauthorized use, reproduction, or download is prohibited.
 * For more information, please consult our support: clientxcms.com/client/support.
 * Year: 2024
 */

namespace App\Modules\Pterodactyl;

use App\DTO\Store\ProductDataDTO;
use App\Models\Provisioning\Server;
use App\Models\Provisioning\SubdomainHost;
use App\Modules\Pterodactyl\Models\PterodactylConfig;
use App\Rules\DomainIsNotRegisted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\RequiredIf;

class PterodactylData extends \App\Abstracts\AbstractProductData
{
    protected array $parameters = ['eggname', 'egg_id', 'nest_id'];

    protected string $namespace = 'pterodactyl';

    /** Fields the client API may return to the customer (ClientXCMS 2.18). */
    public function clientFields(): array
    {
        return ['eggname', 'domain_subdomain'];
    }

    public function primary(ProductDataDTO $productDataDTO): string
    {
        return $productDataDTO->data['eggname'] ?? '';
    }

    public function render(ProductDataDTO $productDataDTO)
    {
        if ($productDataDTO->product == null || $productDataDTO->product->id == null) {
            return 'Product not found';
        }
        $config = $this->getConfig($productDataDTO->product->id);
        if ($config == null) {
            return __('provisioning.product_not_configured');
        }
        $eggnames = $this->getEggs($config->eggs, $config->server_id, $productDataDTO->product->id);

        $data['eggnames'] = $eggnames;
        $data['eggname'] = $productDataDTO->data['eggname'] ?? $eggnames[array_key_first($eggnames)] ?? 'Not found';
        if (app('extension')->extensionIsEnabled('cloudflaresubdomains')){
            $data['subdomains'] = SubdomainHost::getItemsByMetadata("cloudflare_zone_id");
        } else {
            $data['subdomains'] = collect();
        }
        return view($this->namespace.'::product-data', $data)->render();
    }

    public function renderAdmin(ProductDataDTO $productDataDTO)
    {
        $this->namespace = 'pterodactyl_admin';

        return $this->render($productDataDTO);
    }

    public function validate(): array
    {
        if (!app('extension')->extensionIsEnabled('cloudflaresubdomains') || SubdomainHost::count() == 0) {
            return ['eggname' => ['string', 'max:191']];
        }
        return [
            'eggname' => ['string', 'max:191'],
            'domain_subdomain' => ['nullable', 'string', 'max:255', new DomainIsNotRegisted(true), new RequiredIf(function () {
                return request()->input('domain') == null && SubdomainHost::count() > 0;
            })],
            'subdomain' => ['nullable', 'string', 'max:255', Rule::in(SubdomainHost::all()->pluck('domain')->toArray()), new RequiredIf(function () {
                return request()->input('domain') == null && SubdomainHost::count() > 0;
            })],
        ];
    }

    public function parameters(ProductDataDTO $productDataDTO): array
    {
        $eggname = $productDataDTO->parameters['eggname'] ?? null;
        $config = $this->getConfig($productDataDTO->product->id);

        if ($config == null) {
            return [
                'error' => 'Please configure your product data in the admin panel',
            ];
        }
        if ($config->server_id == null) {
            return [
                'error' => 'Please configure your product data in the admin panel',
            ];
        }

        if ($eggname == null) {
            $server = Server::find($config->server_id);
            [$egg, $nest] = explode(PterodactylConfig::DELIMITER, current($config->eggs));
            $request = Http::callApi($server, "nests/$nest/eggs/$egg?include=variables");
            if ($request->status() == 200) {
                $eggname = $request->toJson()->attributes->name;
            } else {
                $eggname = 'Default';
            }
        } else {
            $eggs = $config->eggs;
            [$egg, $nest] = $this->getEgg($eggs, $eggname, $config->server_id);

            if ($egg == null || $nest == null) {
                return [
                    'error' => __('pterodactyl::panel.egg_not_allowed'),
                ];
            }
        }
        if (request()->input('domain_subdomain') != null) {
            $domain = strtolower(request()->input('domain_subdomain') . request()->input('subdomain'));
        } else {
            $domain = null;
        }
        
        return [
            'eggId' => $egg,
            'nestId' => $nest,
            'eggname' => $eggname,
            'domain_subdomain' => $domain,
        ];
    }

    public function getEggs(array $eggsAndNest, int $serverId, int $productId): array
    {
        $names = array_keys($this->eggsByName($eggsAndNest, $serverId));

        return array_combine($names, $names);
    }

    /** @return array{0: string|null, 1: string|null} egg and nest, null when the name is not one of these eggs */
    public function getEgg(array $eggsAndNest, string $eggname, int $serverId): array
    {
        $egg = $this->eggsByName($eggsAndNest, $serverId)[$eggname] ?? null;

        return $egg === null ? [null, null] : explode(PterodactylConfig::DELIMITER, $egg);
    }

    /**
     * Eggs of a product by name. The list is the one of these eggs only, and the name sent with an order is never
     * part of the cache key. A list the panel did not answer for completely is only kept for a minute.
     *
     * @return array<string, string>
     */
    private function eggsByName(array $eggsAndNest, int $serverId): array
    {
        $key = 'pterodactyl_egg_names_'.$serverId.'_'.md5(implode(',', $eggsAndNest));
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $eggs = [];
        $complete = true;
        $server = Server::find($serverId);
        foreach ($eggsAndNest as $value) {
            [$egg, $nest] = explode(PterodactylConfig::DELIMITER, $value);
            $response = Http::callApi($server, "nests/$nest/eggs/$egg");
            if ($response->status() == 200 && isset($response->toJson()->attributes->name)) {
                $eggs[$response->toJson()->attributes->name] ??= $value;
            } elseif (! $response->isMissingOnPanel()) {
                $complete = false;
            }
        }
        Cache::put($key, $eggs, $complete ? now()->addDay() : now()->addMinute());

        return $eggs;
    }

    protected function getConfig(int $productId)
    {
        return PterodactylConfig::where('product_id', $productId)->first();
    }
}
