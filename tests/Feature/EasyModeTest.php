<?php

namespace Tests\Feature;

use Tests\TestCase;

class EasyModeTest extends TestCase
{
    public function test_easy_mode_is_default_and_groups_advanced_navigation_under_more(): void
    {
        $org = $this->makeOrg();
        $admin = $this->makeUser($org);
        $html = $this->actingAs($admin)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('<body class="easy"', $html);
        $this->assertStringContainsString('id="navMoreToggle"', $html);
        // core items are top-level, advanced ones are inside the collapsed group
        $top = substr($html, 0, strpos($html, 'lf-nav-more'));
        $this->assertStringContainsString('href="/leads"', $top);
        $this->assertStringContainsString('href="/follow-ups"', $top);
        $this->assertStringNotContainsString('href="/automation"', $top);
        $this->assertStringContainsString('href="/automation"', $html);
        $this->assertStringContainsString('lf-nav-sub collapsed', $html);
        // language quick switch is visible
        $this->assertStringContainsString('name="locale" value="ur"', $html);
    }

    public function test_full_mode_restores_flat_navigation_and_only_admins_can_switch(): void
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
        $this->assertStringNotContainsString('id="navMoreToggle"', $html);
        $this->assertStringContainsString('href="/automation"', $html);
        $this->api($admin, 'PATCH', 'settings/organization', $payload('weird'))->assertStatus(422);
    }

    public function test_sales_rep_in_easy_mode_sees_only_core_items_they_may_access(): void
    {
        $org = $this->makeOrg();
        $rep = $this->makeUser($org, 'sales_rep');
        $html = $this->actingAs($rep)->get('/')->assertOk()->getContent();
        $this->assertStringContainsString('href="/leads"', $html);
        $this->assertStringNotContainsString('href="/settings"', $html);
        $this->assertStringNotContainsString('href="/integrations"', $html);
    }
}
