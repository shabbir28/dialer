<?php

declare(strict_types=1);

return [
    'provider' => env('TELEPHONY_PROVIDER', 'mock'),
    // Call control: 'mock' records simulations. 'asterisk' also places click-to-call through a loopback Asterisk,
    // and only to the numbers listed in DIALER_LAB_DESTINATIONS.
    'call_provider' => env('DIALER_CALL_PROVIDER', 'mock'),
    // Dead air: a connected call where the customer has said nothing. The agent's row turns black after the first number of seconds
    // and the call is hung up after the second (0 switches that off). Only calls the dialplan armed (TALK_DETECT) are judged.
    'dead_air_show_seconds' => (int) env('DIALER_DEAD_AIR_SHOW_SECONDS', 4),
    'dead_air_hangup_seconds' => (int) env('DIALER_DEAD_AIR_HANGUP_SECONDS', 6),
    // The address of the carrier trunk the call server dials through (its name there is "connectivo"); used to show that trunk's ping on each call.
    'carrier_trunk_host' => env('DIALER_CARRIER_TRUNK_HOST', '108.61.203.154'),
    // A transfer to an outside number shows the customer's number to the person who gets the call (false: the agent's own manual-call number).
    'transfer_shows_customer' => filter_var(env('DIALER_TRANSFER_SHOWS_CUSTOMER', true), FILTER_VALIDATE_BOOL),
    // Owner decision (30 Dec 2026): a lead needs no consent record or list attestation to be dialed. Do Not Call, the internal DNC list,
    // suppression, revocation, expiry and the state calling hours are still enforced. true brings the consent-evidence gate back.
    'consent_evidence_required' => filter_var(env('DIALER_REQUIRE_CONSENT_EVIDENCE', false), FILTER_VALIDATE_BOOL),
    'lab_destinations' => array_values(array_filter(array_map('trim', explode(',', (string) env('DIALER_LAB_DESTINATIONS', ''))))),
    // Where the call server writes call recordings. Empty means calls are not recorded and no recording is listed.
    'recordings' => [
        'directory' => env('ASTERISK_RECORDINGS_DIR', ''),
        'retention_days' => (int) env('DIALER_RECORDING_RETENTION_DAYS', 30),
    ],
    // Programmable voice: the loopback address the call server hands routed calls to (empty turns it off).
    'voice' => [
        'agi' => env('DIALER_VOICE_AGI', '127.0.0.1:4574'),
        // The sound folder language installed on the call server (for example en_US_f_Allison).
        'language' => env('DIALER_VOICE_LANGUAGE', ''),
    ],
    // Server-side progressive dialer. It only dials numbers listed in DIALER_LAB_DESTINATIONS unless DIALER_AUTO_DIAL_ANY is true.
    'auto_dial' => [
        'enabled' => filter_var(env('DIALER_AUTO_DIAL', false), FILTER_VALIDATE_BOOLEAN),
        'any_number' => filter_var(env('DIALER_AUTO_DIAL_ANY', false), FILTER_VALIDATE_BOOLEAN),
        'caller_id' => env('DIALER_AUTO_CALLER_ID', '4425293660'),
        'agent_ring_seconds' => 37,
    ],
    'asterisk' => [
        'host' => env('ASTERISK_AMI_HOST', '127.0.0.1'),
        'port' => (int) env('ASTERISK_AMI_PORT', 5038),
        'username' => env('ASTERISK_AMI_USER', ''),
        'secret' => env('ASTERISK_AMI_SECRET', ''),
        'context' => env('ASTERISK_ORIGINATE_CONTEXT', 'dialer-out'),
        // The call server's call detail log, read only to list calls that did not connect on the trunks. Empty turns the list off.
        'cdr_file' => env('ASTERISK_CDR_FILE', ''),
        // Where the dialer writes audio the call server plays (Safe Harbor Audio). Empty: next to the generated queues file (sounds/).
        'sounds_directory' => env('ASTERISK_SOUNDS_DIRECTORY', ''),
    ],
    // AI assistant. The key is only ever read from the environment; it is never sent to the browser.
    'assistant' => [
        'key' => env('OPENAI_API_KEY', ''),
        'model' => env('OPENAI_MODEL', 'gpt-4.1'),
        'base_url' => rtrim((string) env('OPENAI_BASE_URL', 'https://api.openai.com/v1'), '/'),
        'timeout' => (int) env('OPENAI_TIMEOUT', 25),
        // Optional thinking effort sent to the model (for example low or minimal). Empty leaves the model default.
        'reasoning' => (string) env('OPENAI_REASONING', ''),
    ],
    // Browser phone (WebRTC). The secret is only ever read from the environment and handed to the one member assigned this extension.
    'softphone' => [
        'secret' => env('ASTERISK_SOFTPHONE_SECRET', ''),
        'endpoints_file' => env('ASTERISK_SOFTPHONE_ENDPOINTS_FILE', ''),
        'reserved' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASTERISK_SOFTPHONE_RESERVED', '1002'))))),
        'websocket_url' => env('ASTERISK_WEBSOCKET_URL', ''),
        'did_routes_file' => env('ASTERISK_DID_ROUTES_FILE', ''),
        // Generated queue members (one queue per workspace) for transfers to the queue.
        'queues_file' => env('ASTERISK_QUEUES_FILE', ''),
    ],
    // Set by apply-call-controls.sh once the bot dialplan ([dialer-auto-bot]) is on the call server: until then no call is sent to a bot.
    'bot_dialplan' => (bool) env('DIALER_BOT_DIALPLAN', false),
    // Set by infrastructure/asterisk/apply-call-controls.sh once the call server has [dialer-xfer-out]; until then a transfer to an outside number is refused.
    'outside_transfer_dialplan' => (bool) env('DIALER_XFER_OUT_DIALPLAN', false),
    // The address a voice bot sends its calls to (shown on the Bots screen); the call server listens on UDP 5060.
    'sip_host' => (string) env('DIALER_SIP_HOST', ''),
    // IP allowlist trunks from the SIP Trunk Inventory: generated PJSIP endpoints and the firewall address list.
    'trunks' => [
        'pjsip_file' => env('ASTERISK_TRUNKS_PJSIP_FILE', ''),
        'allow_file' => env('ASTERISK_TRUNKS_ALLOW_FILE', ''),
        'reserved' => array_values(array_filter(array_map('trim', explode(',', (string) env('ASTERISK_TRUNKS_RESERVED', '108.61.203.154'))))),
    ],
];
