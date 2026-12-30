<?php

namespace Tests\Feature;

use Tests\TestCase;

class LegalPageTest extends TestCase
{
    // SPAのフォールバックも200を返すため、未ログインで本文と相互リンクまで検証する。
    public function test_documents_are_public_html_without_the_game_or_payment_mode(): void
    {
        $pages = [
            '/terms' => '利用規約',
            '/privacy' => 'プライバシーポリシー',
            '/tokushoho' => '特定商取引法に基づく表記',
        ];

        foreach ($pages as $path => $title) {
            // 公開性を維持しつつ、全3ページのheadに検索除外の指定があることを確認する。
            $page = $this->get($path)->assertOk()
                ->assertSeeInOrder(['<head>', '<meta name="robots" content="noindex">', '</head>'], false)
                ->assertSeeText(config('legal.operator'))
                ->assertSee('<h1>'.$title.'</h1>', false)
                ->assertSee('href="/"', false)
                ->assertDontSee('<script', false)
                ->assertDontSeeText('模擬決済');
            $this->assertMatchesRegularExpression('~href="'.$path.'"\s+aria-current="page"~', $page->getContent());
            foreach (array_keys($pages) as $url) {
                $page->assertSee('href="'.$url.'"', false);
            }
        }
    }

    public function test_seller_and_privacy_contact_share_public_details(): void
    {
        foreach (['/privacy', '/tokushoho'] as $path) {
            $page = $this->get($path)->assertOk();
            foreach (['trade_name', 'operator', 'address', 'phone', 'hours', 'email'] as $key) {
                $value = config("legal.$key");
                $this->assertNotEmpty($value);
                $page->assertSeeText($value);
            }
            $page->assertSee('mailto:'.config('legal.email'))
                ->assertSee('tel:'.str_replace('-', '', config('legal.phone')));
        }
    }

    public function test_disclosure_uses_shop_packs_and_the_same_validity_as_terms(): void
    {
        // 実際の5万円プランも基本数・特典・合計・税込価格を購入画面とそろえる。
        $this->get('/tokushoho')->assertOk()
            ->assertSeeTextInOrder(['31,250', '7,812', '39,062', '50,000円']);

        // 端数が出るプランでショップと同じ切り捨てになり、固定の価格表に戻らないことを確認する。
        config(['shop.packs' => [1234 => [4567, 7]], 'shop.mock_payments' => false]);
        $this->get('/tokushoho')->assertOk()
            ->assertSeeTextInOrder(['1,234', '86', '1,320', '4,567円'])
            ->assertSeeText('税込')->assertSeeText('Stripe')->assertSeeText('二重')
            ->assertSeeText('付与日から1年間');
        $this->get('/terms')->assertOk()->assertSeeText('付与日から1年間')
            ->assertSeeText('退会')->assertSeeText('未成年');
    }

    public function test_privacy_is_accessible_during_login_and_explains_location_choices(): void
    {
        $this->withSession(['login.challenge' => ['email' => 'test@example.com']])
            ->get('/login/verify-email')->assertOk()
            ->assertSee('href="/terms"', false)->assertSee('href="/privacy"', false);
        $this->get('/privacy')->assertOk()
            ->assertSeeText('現地収穫')->assertSeeText('通常チャット')
            ->assertSeeText('GPSを停止')->assertSeeText('第三者提供記録');
    }
}
