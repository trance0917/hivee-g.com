<?php

namespace Tests\Feature;

use Tests\TestCase;

class SettingsAccessTest extends TestCase
{
    public function test_settings_pages_and_write_endpoint_require_basic_authentication(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $this->withoutVite();

        foreach (['/settings', '/settings/', '/settings/villages', '/settings/api/villages', '/settings/chat-control', '/settings/spirit-tree-sizes', '/settings/items', '/settings/terrain-harvest', '/settings/missing'] as $path) {
            $this->get($path)->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Basic realm="Hivee Settings", charset="UTF-8"');
        }
        $this->postJson('/settings/api/villages')->assertUnauthorized();
        $this->put('/settings/chat-control/1')->assertUnauthorized();
        $this->put('/settings/items/1/price')->assertUnauthorized();
        $this->put('/settings/terrain-harvest/plain')->assertUnauthorized();
        $this->delete('/settings/chat-control/1')->assertUnauthorized();
        $this->get('/')->assertOk();

        $headers = ['Authorization' => 'Basic '.base64_encode('test-admin:test-password')];
        $this->get('/settings', $headers)->assertOk()->assertSee('/settings/villages')->assertSee('/settings/chat-control')->assertSee('/settings/spirit-tree-sizes')->assertSee('/settings/items');
        $preview = $this->get('/settings/spirit-tree-sizes', $headers)->assertOk()->assertViewIs('settings.spirit-tree-sizes')
            ->assertSee('精霊樹のサイズ比較')->assertViewHas('modelStages', fn ($stages) => in_array(1, $stages, true));
        $this->get('/world')->assertOk()->assertViewHas('modelStages', $preview->viewData('modelStages'))
            ->assertSee('data-model-stages="'.json_encode($preview->viewData('modelStages')).'"', false);
        $this->get('/settings/map-setting', $headers)->assertRedirect('/settings/villages');
        $this->get('/settings/missing', $headers)->assertNotFound();
        $this->postJson('/settings/api/villages', [], $headers)->assertUnprocessable();
    }

    public function test_settings_are_unavailable_without_configured_credentials(): void
    {
        config(['settings.username' => null, 'settings.password' => null]);

        $this->get('/settings')->assertStatus(503);
    }
}
