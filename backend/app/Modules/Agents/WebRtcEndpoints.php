<?php

declare(strict_types=1);

namespace App\Modules\Agents;

/**
 * Gives every softphone extension its own browser-phone endpoint on the call server. The secret of an extension is
 * derived from the server secret and the extension number, so nothing is stored per agent. The endpoint block is
 * appended once to a generated file that the call server includes; a server-side watcher reloads it.
 */
final class WebRtcEndpoints
{
    public function __construct(
        #[\SensitiveParameter] private readonly string $master,
        private readonly string $file,
        /** @var list<string> */
        private readonly array $reserved = [],
    ) {}

    public function supports(string $number): bool
    {
        return $this->master !== '' && preg_match('/^[0-9]{2,8}$/D', $number) === 1 && ! in_array($number, $this->reserved, true);
    }

    public function secret(string $number): string
    {
        return substr(hash_hmac('sha256', 'softphone:'.$number, $this->master), 0, 32);
    }

    /** Makes sure the extension exists on the call server. Returns false when it could not be written. */
    public function ensure(string $number): bool
    {
        if (! $this->supports($number)) {
            return false;
        }
        if ($this->file === '') {
            return true; // endpoints are managed by the operator
        }
        $handle = @fopen($this->file, 'c+b');
        if ($handle === false) {
            return false;
        }
        try {
            @chmod($this->file, 0640); // the file holds endpoint secrets
            if (! flock($handle, LOCK_EX)) {
                return false;
            }
            $content = str_replace("\r", '', (string) stream_get_contents($handle));
            if (! str_contains($content, "\n[".$number."]\ntype=endpoint") && ! str_starts_with($content, '['.$number."]\ntype=endpoint")) {
                fseek($handle, 0, SEEK_END);
                fwrite($handle, str_replace("\r", '', $this->block($number)));
                fflush($handle);
            }
            flock($handle, LOCK_UN);

            return true;
        } finally {
            fclose($handle);
        }
    }

    private function block(string $number): string
    {
        $secret = $this->secret($number);

        return <<<CONF

[{$number}]
type=endpoint
transport=transport-ws
context=internal
disallow=all
allow=opus,ulaw,alaw
webrtc=yes
direct_media=no
rtp_symmetric=yes
force_rport=yes
rewrite_contact=yes
dtmf_mode=rfc4733
auth={$number}
aors={$number}
callerid=Softphone {$number} <{$number}>

[{$number}]
type=auth
auth_type=userpass
username={$number}
password={$secret}

[{$number}]
type=aor
max_contacts=1
remove_existing=yes

CONF;
    }
}
