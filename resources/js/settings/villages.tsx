import { createRoot } from 'react-dom/client';
import VillageMapEditor from './VillageMapEditor';

const container = document.getElementById('village-map-editor');
if (container) {
    createRoot(container).render(
        <VillageMapEditor
            prefectures={JSON.parse(container.dataset.prefectures ?? '[]')}
            terrains={JSON.parse(container.dataset.terrains ?? '[]')}
        />,
    );
}
