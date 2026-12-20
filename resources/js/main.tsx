import './bootstrap'; // Laravelの通信設定をAppより先に読み込む。
import {createRoot} from 'react-dom/client';
import App from './App';

// 初期データの取得と購読はApp配下のストアとフックで管理する。設定画面の別エントリーでは起動しない。
const container = document.getElementById('app');
if (container) {
    createRoot(container).render(<App/>);
}
