<?php

namespace Tests\Feature;

use App\Models\LeadStatus;
use Tests\TestCase;

/** Simple mode (v2.0, the default): five screens, five stages, short forms. Advanced mode restores everything. */
class SimpleModeTest extends TestCase
{
    public function test_simple_mode_is_default_and_shows_only_the_five_core_screens(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<body class="easy"', $html);

        $nav = substr($html, strpos($html, '<ul class="lf-nav">'));
        $nav = substr($nav, 0, strpos($nav, '</ul>'));
        preg_match_all('/href="([^"]+)"/', $nav, $m);
        $this->assertSame(['/', '/leads', '/whatsapp', '/follow-ups', '/settings'], $m[1]);
        // no "More" group, and nothing advanced anywhere in the sidebar
        $this->assertStringNotContainsString('navMoreToggle', $html);
        foreach (['/automation', '/pipeline', '/campaigns', '/audiences', '/analytics', '/contacts'] as $path) {
            $this->assertStringNotContainsString('href="'.$path.'"', $nav);
        }
        // language quick switch is visible
        $this->assertStringContainsString('name="locale" value="ur"', $html);
    }

    public function test_settings_links_to_team_connections_and_import_in_simple_mode(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $html = $this->actingAs($admin)->get('/settings')->assertOk()->getContent();
        $links = substr($html, strpos($html, 'id="settingsLinks"'));
        $links = substr($links, 0, 1500);
        foreach (['/team', '/integrations', '/imports'] as $path) {
            $this->assertStringContainsString('href="'.$path.'"', $links);
        }
        // those screens keep Settings highlighted so people know where they are
        $team = $this->actingAs($admin)->get('/team')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#href="/settings" class="active"#', $team);
    }

    public function test_advanced_mode_restores_full_navigation_and_only_admins_can_switch(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $rep = $this->makeUser($org, 'sales_rep');
        $this->api($rep, 'PATCH', 'settings/organization', ['settings' => ['ui_mode' => 'full']])->assertForbidden();

        $show = $this->api($admin, 'GET', 'settings')->assertOk()->json('data');
        $payload = fn (string $mode) => ['name' => $org->name, 'timezone' => $org->timezone, 'currency' => $org->currency, 'default_country' => $org->default_country, 'settings' => array_merge($show['settings'], ['ui_mode' => $mode])];
        $this->api($admin, 'PATCH', 'settings/organization', $payload('full'))->assertOk();
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<body class=""', $html);
        $this->assertStringContainsString('href="/automation"', $html);
        $this->assertStringContainsString('href="/pipeline"', $html);
        $this->assertStringNotContainsString('id="settingsLinks"', $this->actingAs($admin)->get('/settings')->getContent());
        $this->api($admin, 'PATCH', 'settings/organization', $payload('weird'))->assertStatus(422);
    }

    public function test_sales_rep_in_simple_mode_sees_only_core_items_they_may_access(): void
    {
        $org = $this->makeOrg();
        $rep = $this->makeUser($org, 'sales_rep');
        $html = $this->actingAs($rep)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('href="/leads"', $html);
        $this->assertStringNotContainsString('href="/settings"', $html);
        $this->assertStringNotContainsString('href="/integrations"', $html);
    }

    public function test_lookups_offer_five_stages_that_cover_every_pipeline_meaning(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $lk = $this->api($admin, 'GET', 'lookups')->assertOk()->json('data');
        $this->assertSame(['new', 'contacted', 'interested', 'won', 'lost'], array_column($lk['stages'], 'key'));

        $covered = array_merge(...array_column($lk['stages'], 'semantics'));
        $this->assertSame(count($covered), count(array_unique($covered)), 'a pipeline meaning belongs to exactly one stage');
        $this->assertEqualsCanonicalizing(\App\Enums\StatusSemantic::values(), $covered);

        $byKey = array_column($lk['stages'], null, 'key');
        foreach ($byKey as $key => $stage) {
            $this->assertNotNull($stage['status_id'], "$key has a pipeline stage to move to");
        }
        $this->assertSame($this->lookup($org, LeadStatus::class, 'new'), $byKey['new']['status_id']);
        $this->assertSame($this->lookup($org, LeadStatus::class, 'contact_attempted'), $byKey['contacted']['status_id']);
        $this->assertSame($this->lookup($org, LeadStatus::class, 'lost'), $byKey['lost']['status_id']);
        $this->assertSame('lost_reason', $byKey['lost']['requires_reason']);
        $this->assertSame('lost', $byKey['lost']['category']);
    }

    public function test_stage_falls_back_to_another_stage_of_the_group_when_the_target_is_disabled(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $this->inOrg($org, fn () => LeadStatus::where('key', 'contact_attempted')->update(['is_active' => false]));
        $byKey = array_column($this->api($admin, 'GET', 'lookups')->json('data.stages'), null, 'key');
        $this->assertSame($this->lookup($org, LeadStatus::class, 'no_response'), $byKey['contacted']['status_id']);
    }

    public function test_leads_carry_their_stage_and_can_be_filtered_by_it(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $new = $this->createLead($org, $admin);
        $noResponse = $this->createLead($org, $admin);
        $qualified = $this->createLead($org, $admin);
        $lost = $this->createLead($org, $admin);
        $this->assertSame('new', $new['status']['stage']);

        $move = fn (array $lead, string $key, ?string $reason = null) => $this->api($admin, 'POST', "leads/{$lead['id']}/status",
            ['lead_status_id' => $this->lookup($org, LeadStatus::class, $key), 'reason' => $reason])->assertOk()->json('data');
        $this->assertSame('contacted', $move($noResponse, 'no_response')['status']['stage']);
        $this->assertSame('interested', $move($qualified, 'qualified')['status']['stage']);
        $this->assertSame('lost', $move($lost, 'not_interested', 'Bought elsewhere')['status']['stage']);

        $ids = fn (array $q) => array_column($this->api($admin, 'GET', 'leads', $q)->assertOk()->json('data'), 'id');
        $this->assertSame([$new['id']], $ids(['stage' => 'new']));
        $this->assertSame([$noResponse['id']], $ids(['stage' => 'contacted']));
        $this->assertSame([$qualified['id']], $ids(['stage' => 'interested']));
        $this->assertSame([$lost['id']], $ids(['stage' => 'lost']));
        $this->assertSame([], $ids(['stage' => 'won']));
        // unknown or malformed values are ignored rather than erroring
        $this->assertCount(4, $ids(['stage' => 'nope']));
        $this->assertCount(4, $ids(['stage' => ['new']]));
    }

    public function test_dashboard_reports_won_this_month(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $won = $this->createLead($org, $admin);
        $old = $this->createLead($org, $admin);
        $this->createLead($org, $admin);
        $wonId = $this->lookup($org, LeadStatus::class, 'won');
        $this->api($admin, 'POST', "leads/{$won['id']}/status", ['lead_status_id' => $wonId])->assertOk();
        $this->api($admin, 'POST', "leads/{$old['id']}/status", ['lead_status_id' => $wonId])->assertOk();
        $this->inOrg($org, fn () => \App\Models\Lead::whereKey($old['id'])->update(['converted_at' => now()->subMonths(2)]));

        $s = $this->api($admin, 'GET', 'dashboard', ['range' => 'today'])->assertOk()->json('data.summary');
        $this->assertSame(1, $s['won_this_month']);
        $this->assertSame(3, $s['new_today']);
        $this->assertSame(3, $s['awaiting_first_contact'] + 2); // the two won leads are closed, one is still waiting
    }
}
