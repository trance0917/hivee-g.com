import {defineConfig} from 'vite';
import laravel from 'laravel-vite-plugin';
import react from '@vitejs/plugin-react';
import tailwindcss from '@tailwindcss/vite';
import path from 'path';
import fs from 'fs';

// お使いのドメインに合わせて設定
const domain = 'local.hivee-g.com';
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/main.tsx', 'resources/js/settings/villages.tsx',
                // 解説ページ単独では地図、音声、ログイン処理を読み込まない。
                'resources/js/pages/PlayGuide.tsx',
                // 討伐・村独自ドロップの地図は管理者がマスを選ぶときだけ読み込む。
                'resources/js/settings/spirit-tree-sizes.ts', 'resources/js/settings/bosses.ts',
                // 地形別の比較と差し替え案のメモは管理画面内で完結させる。
                'resources/js/settings/terrainDrops.ts',
                // プレゼント管理画面だけで画像付きの品目選択を読み込む。
                'resources/js/settings/villageDrops.ts', 'resources/js/settings/gifts.tsx',
                // プレゼントと祝福の管理画面で品目選択を共用する。
                'resources/js/settings/blessings.tsx'],
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    // ↓ これを追加するだけ！
    optimizeDeps: {
        exclude: ['maplibre-gl']
    },
    resolve: {
        alias: {
            '@': path.resolve(import.meta.dirname, 'resources/js'),
        },
    },
    server: {
        host: true,
        cors: true,
        port: 5200, // ポートを変えたいなら 5200 などに変更
        https: {
            // 証明書のパスを環境に合わせて指定してね
            key: fs.readFileSync(`/etc/letsencrypt/live/${domain}/privkey.pem`),
            cert: fs.readFileSync(`/etc/letsencrypt/live/${domain}/cert.pem`),
        },
        hmr: {
            host: domain, // これでブラウザ側が wss://hivee-g.com で繋ぎにいく
        },
        watch: {
            usePolling: false,
        },
    },
});
