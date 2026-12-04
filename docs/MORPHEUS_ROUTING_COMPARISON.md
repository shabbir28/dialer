# Morpheus routing and Custom Dialer API reference

The review covered the signed-in Morpheus campaign and SIP trunk controls and the vendor's public Call-Control API documentation. The campaign editor exposed separate trunk choices for manual dialing, predictive dialing and transfers. It also showed separate ringing timers and an ordered caller-ID source list. The trunk editor described routing filters used to exclude carriers during failover. These controls establish the visible operator workflow. The exact server chain, SIP proxy, retries and production capacity remain unverified. [Morpheus campaign editor](https://apexone.morpheus.cx/new/campaigns) · [SIP Trunks](https://apexone.morpheus.cx/new/trunks)

The public reference describes tenant-bound credentials with feature grants sent in the bearer or API-key header. It documents live call actions, queues and conferences alongside dialer entities. The server and SIP engine handling individual calls remain unverified. [Getting started](https://developers.morpheus.cx/reference/getting-started) · [Authentication](https://developers.morpheus.cx/reference/authentication)

Names shown in the trunk editor, including `expire-seconds`, `retry-seconds` and `register-proxy`, match documented FreeSWITCH Sofia gateway parameters. This suggests Sofia-compatible gateway configuration. The runtime topology remains unverified. [FreeSWITCH gateway reference](https://developer.signalwire.com/freeswitch/users-and-endpoints/gateways/)

## Custom Dialer routing chain

```mermaid
flowchart LR
    A["Published campaign and call kind"] --> B["Match dialplan and group"]
    B --> C["Voice-node channels and optional OpenSIPS sample"]
    C --> D["Check trunk lifecycle, filters, driver and capacity"]
    D --> E["Use eligible campaign trunk or select an eligible fallback"]
```

Custom Dialer implements this chain in a Laravel simulation over organization-owned PostgreSQL records. A manual, automatic or transfer preview reads the selected role from the active published campaign revision. Draft edits cannot change the result. An eligible preferred trunk wins. When the preference cannot qualify, the existing rotation chooses from eligible trunks in the same destination group. The selected dialplan entry still determines the bridge size and failure to find a route stops the preview.

The response includes the campaign revision, preferred trunk, selection mode and ordered decision steps. Inbound IVR and queue previews remain under their own local workflows. Contact consent belongs to the compliance workflow and remains a prerequisite for any future live execution. [Route behavior](architecture/TELEPHONY_ROUTING.md) · [Preview contract](../backend/resources/openapi/modules/telephony-preview.json)

| Layer | Local behavior | Native verification still needed |
|---|---|---|
| Call configuration | Laravel reads published campaign settings, dialplan entries and caller-ID configuration. Route preview uses the campaign's trunk roles. | Runtime caller-ID priority evaluation and provider timers. |
| SIP proxy and voice engines | The planner can read a pasted OpenSIPS capacity sample. It models Asterisk drivers and remote FreeSWITCH or Go SIP peers from saved profiles. | Approved topology, installed versions, SIP and media interoperability, actual capacity and failover behavior. |
| HTTP integrations | Call-Control operations use tenant-scoped API keys and published permissions. Call reads use simulated observations. | Live hangup, bridge, transfer and conference control are outside the local release. |

## Local developer reference

Open [API Reference](http://127.0.0.1:5173/api-reference) directly or through **Access → API Keys → API docs**. It reads the running application's OpenAPI document and provides searchable operation groups, authentication and grant requirements, cURL and JavaScript examples, parameters and response schemas. Its deep links identify operations by the published OpenAPI ID. [Raw contract](http://127.0.0.1:5173/api/v1/openapi.json) · [Authentication and request conventions](architecture/API_ARCHITECTURE.md)
