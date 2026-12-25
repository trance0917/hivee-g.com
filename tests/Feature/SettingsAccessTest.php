<?php

namespace Tests\Feature;

use Tests\TestCase;

class SettingsAccessTest extends TestCase
{
    public function test_settings_pages_and_write_endpoint_require_basic_authentication(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $this->withoutVite();

        foreach (['/settings', '/settings/', '/settings/villages', '/settings/api/villages', '/settings/chat-control', '/settings/spirit-tree-sizes', '/settings/items', '/settings/terrain-drops', '/settings/terrain-harvest', '/settings/missing'] as $path) {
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

    public function test_settings_top_groups_each_existing_destination_once(): void
    {
        config(['settings.username' => 'test-admin', 'settings.password' => 'test-password']);
        $this->withoutVite();
        $page = $this->withBasicAuth('test-admin', 'test-password')->get('/settings')->assertOk();

        // グループを増減したときに、既存の入口が消えたり二重に並んだりしないことを確認する。
        $groups = [
            // 本番決済とゲーム内取引の調査先は別々に辿れる。
            '運営・決済' => ['operations', 'purchases', 'ledger', 'sales', 'support'],
            'ユーザー管理' => ['users', 'users/create'],
            '通報・チャット' => ['reports', 'chat-control'],
            // 公開記事の管理も同じ認証が必要な運営メニューにまとめる。
            'イベント・報酬' => ['announcements', 'bosses', 'treasures', 'gifts', 'forge', 'login-bonuses'],
            '村・精霊樹' => ['villages', 'spirit-tree', 'spirit-tree-sizes'],
            // 比較表は一覧から直接開けるよう、品目マスタと収穫時間の間に置く。
            '収穫・アイテム' => ['items', 'terrain-drops', 'terrain-harvest', 'village-drops'],
            'ショップ' => ['shop-bundles', 'shop-gachas'],
        ];
        $menu = [];
        foreach ($groups as $title => $paths) {
            $menu[] = $title;
            foreach ($paths as $path) {
                $link = 'href="'.url('/settings/'.$path).'"';
                $menu[] = $link;
                $this->assertSame(1, substr_count($page->getContent(), $link), $path);
            }
            $menu[] = '</details>';
        }
        $page->assertSeeInOrder($menu, false);
    }

    public function test_settings_are_unavailable_without_configured_credentials(): void
    {
        config(['settings.username' => null, 'settings.password' => null]);

        $this->get('/settings')->assertStatus(503);
    }
}
