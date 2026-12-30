<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SpiritTreeSettingsTest extends TestCase
{
    private const PATH = '/settings/spirit-tree';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['settings.username' => 'admin', 'settings.password' => 'secret']);
        // 設定は全村に適用されるので、試験用のインメモリDB以外には書き込まない。
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());
        (require database_path('migrations/2026_12_19_010000_create_spirit_tree_events.php'))->up();
    }

    private function form(int $level): array
    {
        $page = $this->get(self::PATH.'?level='.$level)->assertOk()->assertViewHas('level', $level);
        $blank = ['normal' => '', 'rare' => '', 'super_rare' => '', 'epic' => ''];

        return ['version' => $page->viewData('version'), 'requirements' => ['harvest' => $blank, 'boss' => $blank]];
    }

    public function test_only_settings_admins_can_read_and_write_the_configured_milestones(): void
    {
        $this->get(self::PATH)->assertUnauthorized();
        $this->put(self::PATH.'/5')->assertUnauthorized();
        $this->withBasicAuth('admin', 'secret');
        $this->get('/settings')->assertOk()->assertSee('精霊樹の成長条件');
        $this->get(self::PATH)->assertOk()->assertViewHas('level', 5)
            ->assertViewHas('levels', fn ($levels) => array_keys($levels) === range(5, 100, 5))
            ->assertSee('収穫物')->assertSee('ボス素材')->assertSee('エピック');
        foreach ([0, 6, 105] as $level) {
            $this->get(self::PATH.'?level='.$level)->assertNotFound();
            $this->put(self::PATH.'/'.$level)->assertNotFound();
        }
        $this->assertDatabaseCount('spirit_tree_requirements', 0);
    }

    public function test_selected_level_shows_the_last_step_and_cumulative_exp(): void
    {
        $this->withBasicAuth('admin', 'secret');
        // 5レベル分の差や累計を、直前の1レベルに必要なEXPとして表示しない。
        // 10レベルごとに増加幅が倍になった後半も、桁区切りまで照合する。
        foreach ([10 => [1300, 8100], 95 => [767_300, 11_181_600], 100 => [1_023_300, 15_786_100]] as $level => [$required, $total]) {
            $this->get(self::PATH.'?level='.$level)->assertOk()
                ->assertSeeTextInOrder([
                    'Lv.'.($level - 1).' → Lv.'.$level,
                    '必要EXP　'.number_format($required),
                    '必要な累計EXP　'.number_format($total),
                ]);
        }
    }

    public function test_saved_counts_are_independent_by_level_source_and_grade(): void
    {
        $this->withBasicAuth('admin', 'secret');
        $form = $this->form(5);
        $form['requirements']['harvest']['epic'] = '5';
        $form['requirements']['boss']['epic'] = '3';
        $this->put(self::PATH.'/5', $form)->assertSessionHasNoErrors()->assertRedirect(self::PATH.'?level=5');
        $this->put(self::PATH.'/10', $this->form(10))->assertSessionHasNoErrors();
        $page = $this->get(self::PATH.'?level=5')->assertOk();
        $settings = $page->viewData('settings');
        $this->assertSame(5, $settings[5]['harvest']['epic']);
        $this->assertSame(3, $settings[5]['boss']['epic']);
        $this->assertSame(0, $settings[5]['boss']['rare']);
        $this->assertSame(0, $settings[10]['harvest']['epic']);
        $this->assertSame(0, $settings[10]['boss']['epic']);

        // 古い画面からの変更では先に保存した条件を消せない。最新の画面で0を指定すれば解除できる。
        $form['requirements']['harvest']['epic'] = '0';
        $this->put(self::PATH.'/5', $form)->assertSessionHasErrors('version');
        $this->assertSame($settings[5], $this->get(self::PATH)->viewData('settings')[5]);
        $this->put(self::PATH.'/5', $this->form(5))->assertSessionHasNoErrors();
        $this->assertSame($settings[10], $this->get(self::PATH)->viewData('settings')[5]);
    }

    public function test_invalid_or_incomplete_counts_cannot_replace_requirements(): void
    {
        $this->withBasicAuth('admin', 'secret');
        $form = $this->form(5);
        foreach ([-1, 1.5, 1000000, true, '5個'] as $invalid) {
            $form['requirements']['boss']['rare'] = $invalid;
            $this->putJson(self::PATH.'/5', $form)->assertUnprocessable()->assertJsonValidationErrors('requirements.boss.rare');
        }
        unset($form['requirements']['boss']['rare']);
        $this->putJson(self::PATH.'/5', $form)->assertUnprocessable();
        $form['requirements']['boss']['item_id'] = 5;
        $this->putJson(self::PATH.'/5', $form)->assertUnprocessable();
        $this->assertDatabaseCount('spirit_tree_requirements', 0);
    }
}
