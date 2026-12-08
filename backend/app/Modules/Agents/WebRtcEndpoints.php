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

    /**
     * A reserved number keeps its own numeric endpoint (for example a desk phone). A personal browser line of that
     * number has a different endpoint name, so it is still allowed.
     */
    public function supports(string $number, ?string $username = null): bool
    {
        $own = $username === null || $username === $number;

        return $this->master !== '' && preg_match('/^[0-9]{2,8}$/D', $number) === 1 && ! ($own && in_array($number, $this->reserved, true));
    }

    public function secret(string $number): string
    {
        return substr(hash_hmac('sha256', 'softphone:'.$number, $this->master), 0, 32);
    }

    /** Makes sure the extension exists on the call server. Returns false when it could not be written. */
    public function ensure(string $number, string $username): bool
    {
        if (! $this->supports($number, $username) || ($username !== $number && !preg_match('/^sa-[1-9][0-9]*-[1-9][0-9]*-'.preg_quote($number, '/').'$/D', $username))) {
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
            if (! str_contains("\n".$content, "\n[".$username."]\ntype=endpoint")) {
                fseek($handle, 0, SEEK_END);
                fwrite($handle, str_replace("\r", '', $this->block($number, $username)));
                fflush($handle);
            }
            flock($handle, LOCK_UN);

            return true;
        } finally {
            fclose($handle);
        }
    }

    private function block(string $number, string $username): string
    {
        $secret = $this->secret($username);

        return <<<CONF

[{$username}]
type=endpoint
transport=transport-ws
context=internal
disallow=all
allow=ulaw,alaw
webrtc=yes
direct_media=no
rtp_symmetric=yes
force_rport=yes
rewrite_contact=yes
dtmf_mode=rfc4733
auth={$username}
aors={$username}
callerid=Softphone {$number} <{$number}>

[{$username}]
type=auth
auth_type=userpass
username={$username}
password={$secret}

[{$username}]
type=aor
max_contacts=1
remove_existing=yes

CONF;
    }
}
