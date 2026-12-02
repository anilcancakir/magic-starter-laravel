<?php

namespace AnilcanCakir\MagicStarter\Http\Resources;

use AnilcanCakir\MagicStarter\Models\DeviceCode;
use AnilcanCakir\MagicStarter\Support\DeviceUserCodes;
use AnilcanCakir\MagicStarter\Support\NetworkAddress;
use AnilcanCakir\MagicStarter\Support\SessionAgent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a person reads before approving a device code: which device asked, where from, and whether it sits on the
 * approver's own network.
 *
 * The issuing address and the raw user agent never leave, only what they say: the parsed agent, the edge's country
 * and the `same_network` verdict.
 *
 * @mixin DeviceCode
 */
class DeviceCodeResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'user_code' => DeviceUserCodes::display($this->user_code),
            'device' => [
                'agent' => SessionAgent::parse((string) $this->issue_user_agent),
                'reported_name' => $this->reported_name,
            ],
            'issued_at' => $this->created_at,
            'issue_country' => $this->issue_country,
            'approver_country' => NetworkAddress::country($request),
            'same_network' => NetworkAddress::sameNetwork($request->ip(), $this->issue_ip),
        ];
    }
}
