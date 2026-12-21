<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Modules\Identity\User;
use App\Modules\Voice\VoiceBots;
use Illuminate\Support\Str;

final class VoiceBotTest extends WorkspaceTestCase
{
    private int $org;
    private int $campaign;

    protected function setUp(): void
    {
        parent::setUp();
        [$super, $organization] = $this->member();
        $this->org = $organization->id;
        $this->asMember($super);
        $this->campaign = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'B'.Str::upper(Str::random(5)), 'name' => 'Bot campaign', 'kind' => 'outreach'])->assertCreated()->json('data.id');
    }

    private function url(string $suffix = ''): string
    {
        return '/api/v1/organizations/'.$this->org.'/bots'.$suffix;
    }

    private function body(array $over = []): array
    {
        return $over + ['name' => 'Voice bot', 'ip' => '203.0.113.10', 'did' => null, 'campaign_id' => $this->campaign, 'active' => false];
    }

    public function test_a_bot_is_registered_listed_changed_and_removed(): void
    {
        $id = $this->postJson($this->url(), $this->body(['did' => '(442) 555-0100']))->assertCreated()->assertJsonPath('data.did', '4425550100')->assertJsonPath('data.active', false)->json('data.id');
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.bots.0.name', 'Voice bot')->assertJsonPath('data.bots.0.campaign', 'Bot campaign')->assertJsonPath('data.campaigns.0.id', $this->campaign)
            ->assertJsonPath('data.handover.extension', $this->org <= 9 ? '8888'.$this->org : null)->assertJsonPath('data.handover.queue', 'org'.$this->org.'support')->assertJsonPath('data.handover.port', 5060);
        $this->putJson($this->url('/'.$id), $this->body(['did' => '77777', 'active' => true, 'ip' => '65.108.15.117']))->assertOk()->assertJsonPath('data.active', true)->assertJsonPath('data.did', '77777');
        self::assertSame(['id' => (int) $id, 'name' => 'Voice bot', 'did' => '77777', 'endpoint' => 'trk-65-108-15-117'], VoiceBots::forCampaign($this->org, $this->campaign));
        // A range or an IPv6 address has no single address to dial, so such a bot cannot be switched on.
        $this->putJson($this->url('/'.$id), $this->body(['did' => '77777', 'active' => true, 'ip' => '10.0.0.0/8']))->assertUnprocessable();
        $this->putJson($this->url('/'.$id), $this->body(['did' => '77777', 'active' => true, 'ip' => '2001:db8::1']))->assertUnprocessable();
        $this->putJson($this->url('/'.$id), $this->body(['did' => '77777', 'active' => true, 'ip' => '65.108.15.117']))->assertOk();
                $this->deleteJson($this->url('/'.$id))->assertOk();
        self::assertNull(VoiceBots::forCampaign($this->org, $this->campaign));
        $this->putJson($this->url('/'.$id), $this->body())->assertNotFound();
    }

    public function test_a_bot_is_chosen_for_one_group_of_the_campaign_in_the_listing(): void
    {
        $group = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'G'.Str::upper(Str::random(5)), 'name' => 'Group', 'kind' => 'outreach', 'parent_id' => $this->campaign])->assertCreated()->json('data.id');
        $bot = $this->postJson($this->url(), $this->body(['did' => '77777', 'active' => true, 'ip' => '65.108.15.117']))->assertCreated()->json('data.id');
        // Without a choice the bot of the whole campaign serves its groups as before.
        self::assertSame($bot, VoiceBots::forCampaign($this->org, $group)['id']);
        $this->putJson($this->url('/campaigns/'.$group), ['bot_id' => null])->assertOk();
        self::assertNull(VoiceBots::forCampaign($this->org, $group), 'a group set to no bot dials without one');
        self::assertSame($bot, VoiceBots::forCampaign($this->org, $this->campaign)['id']);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.assignments.0.campaign_id', $group)->assertJsonPath('data.assignments.0.bot_id', null);
        $this->putJson($this->url('/campaigns/'.$group), ['bot_id' => $bot])->assertOk();
        self::assertSame($bot, VoiceBots::forCampaign($this->org, $group)['id']);
        // A bot of another campaign, an unknown bot and a missing field are refused.
        $other = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'O'.Str::upper(Str::random(5)), 'name' => 'Other', 'kind' => 'outreach'])->assertCreated()->json('data.id');
        $this->putJson($this->url('/campaigns/'.$other), ['bot_id' => $bot])->assertUnprocessable();
        $this->putJson($this->url('/campaigns/'.$group), ['bot_id' => 999999])->assertUnprocessable();
        $this->putJson($this->url('/campaigns/'.$group), [])->assertUnprocessable();
        $this->putJson($this->url('/campaigns/999999'), ['bot_id' => null])->assertNotFound();
    }

    public function test_the_ping_lists_every_bot_and_never_probes_a_private_address(): void
    {
        $private = $this->postJson($this->url(), $this->body(['name' => 'Private bot', 'ip' => '10.1.2.3']))->assertCreated()->json('data.id');
        $range = $this->postJson($this->url(), $this->body(['name' => 'Range bot', 'ip' => '203.0.113.0/24']))->assertCreated()->json('data.id');
        $this->getJson($this->url('/ping'))->assertOk()->assertJsonCount(2, 'data.pings')->assertJsonPath('data.pings.0.status', 'unsupported')->assertJsonPath('data.pings.0.ms', null)
            ->assertJsonPath('data.pings.1.status', 'unsupported')->assertJsonStructure(['data' => ['checked_at']]);
        self::assertNotSame($private, $range);
    }

    public function test_the_bots_address_is_written_for_the_call_server_and_its_status_is_shown(): void
    {
        $allow = tempnam(sys_get_temp_dir(), 'al');
        config(['dialer.trunks.pjsip_file' => tempnam(sys_get_temp_dir(), 'pj'), 'dialer.trunks.allow_file' => $allow]);
        $this->postJson($this->url(), $this->body(['name' => 'Testing', 'ip' => '65.108.15.117', 'did' => '99999']))->assertCreated()->assertJsonPath('data.whitelist', 'unknown');
        self::assertStringContainsString("65.108.15.117 5060\n", file_get_contents($allow));
        $this->postJson($this->url(), $this->body(['name' => 'Range bot', 'ip' => '10.0.0.0/8']))->assertCreated()->assertJsonPath('data.whitelist', 'unsupported');
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.bots.0.whitelist', 'unsupported');
    }

    public function test_the_ip_name_did_and_campaign_are_validated(): void
    {
        foreach ([['ip' => 'not-an-ip'], ['ip' => '10.0.0.1/40'], ['ip' => '10.0.0.1/24/3'], ['name' => ''], ['name' => 'bad;name'], ['did' => '12'], ['campaign_id' => 99999999]] as $bad) {
            $this->postJson($this->url(), $this->body($bad))->assertUnprocessable();
        }
        $this->postJson($this->url(), $this->body(['ip' => '10.0.0.0/8']))->assertCreated();
        $this->postJson($this->url(), $this->body(['ip' => '10.0.0.1']))->assertUnprocessable(); // the name is taken
    }

    public function test_a_bot_needs_its_did_to_be_switched_on_and_a_campaign_has_one_active_bot(): void
    {
        $this->postJson($this->url(), $this->body(['active' => true]))->assertUnprocessable();
        $this->postJson($this->url(), $this->body(['did' => '4425550100', 'active' => true]))->assertCreated();
        $this->postJson($this->url(), $this->body(['name' => 'Second bot', 'did' => '4425550101', 'active' => true]))->assertUnprocessable();
        $this->postJson($this->url(), $this->body(['name' => 'Second bot', 'did' => '4425550101', 'active' => false]))->assertCreated();
        // A bot without a number takes no calls even when its campaign is set.
        self::assertSame('4425550100', VoiceBots::forCampaign($this->org, $this->campaign)['did']);
    }

    public function test_a_group_cannot_have_a_bot_and_an_agent_cannot_manage_bots(): void
    {
        $group = $this->postJson('/api/v1/organizations/'.$this->org.'/campaigns', ['code' => 'G'.Str::upper(Str::random(5)), 'name' => 'Group', 'kind' => 'outreach', 'parent_id' => $this->campaign])->assertCreated()->json('data.id');
        $this->postJson($this->url(), $this->body(['campaign_id' => $group]))->assertUnprocessable();
        $id = $this->postJson('/api/v1/identity/users', ['name' => 'Plain agent', 'email' => 'bot.'.Str::lower(Str::random(6)).'@goconnectivo.com', 'password' => 'Agent-12345678',
            'role' => 'agent', 'organization_id' => $this->org])->assertCreated()->json('data.id');
        $this->asMember(User::findOrFail($id));
        $this->postJson($this->url(), $this->body(['name' => 'Agent bot']))->assertForbidden();
    }
}
