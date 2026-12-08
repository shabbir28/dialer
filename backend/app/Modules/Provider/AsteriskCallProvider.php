<?php

declare(strict_types=1);

namespace App\Modules\Provider;

use App\Modules\CallControl\PhoneNumber;
use RuntimeException;
use Illuminate\Support\Str;

/**
 * Live adapter for click-to-call through a local Asterisk. Asterisk first rings the agent's extension; when the
 * agent answers, the dialplan context dials the destination through the carrier trunk. Every other operation is
 * still a simulation. The caller must already have passed the contact check; this class never decides eligibility.
 */
final class AsteriskCallProvider implements CallProvider
{
    public function __construct(private readonly AsteriskManager $manager, private readonly MockCallProvider $simulation, private readonly string $context) {}

    public function supports(string $operation): bool
    {
        return $operation === 'click-to-call';
    }

    public function perform(int $organizationId, string $operation, array $parameters): array
    {
        if (! $this->supports($operation)) {
            return $this->simulation->perform($organizationId, $operation, $parameters);
        }
        $extension = (string) ($parameters['extension'] ?? '');
        $destination = PhoneNumber::digits((string) ($parameters['destination'] ?? ''));
        if (! preg_match('/^[0-9]{2,8}$/D', $extension) || ! preg_match('/^[0-9]{7,15}$/D', $destination)) {
            throw new RuntimeException('Click-to-call needs a numeric extension and destination.');
        }
        $endpoint = $parameters['browser_endpoint'] ?? $extension;
        if ($endpoint !== $extension && !preg_match("/^sa-{$organizationId}-[1-9][0-9]*-{$extension}$/D", $endpoint)) {
            throw new RuntimeException('Invalid browser endpoint.');
        }
        $actionId = 'dialer-'.Str::uuid();
        $response = $this->manager->action('Originate', [
            'Channel' => 'PJSIP/'.$endpoint,
            'Context' => $this->context,
            'Exten' => $destination,
            'Priority' => '1',
            'CallerID' => 'Dialer <'.$destination.'>',
            'Timeout' => '30000',
            'Async' => 'true',
            'ActionID' => $actionId,
        ]);
        if (($response['Response'] ?? '') !== 'Success') {
            throw new RuntimeException('The call server did not accept the call.');
        }

        return ['mode' => 'live', 'dispatched' => true, 'provider_ref' => $actionId];
    }
}
