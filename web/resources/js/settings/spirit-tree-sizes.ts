import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import { H3_RESOLUTION } from '../pages/world/map/config';
import { readSpiritTreeGrowth } from '../pages/world/map/spiritTreeGrowth';
import TreeSizePreview from './TreeSizePreview';
import { createTreeSamples } from './spiritTreeSamples';

// 表示コンポーネントの再読み込みと、ページにつき一度だけ行う起動を分ける。
const container = document.getElementById('spirit-tree-sizes');
if (container) {
    const samples = createTreeSamples(readSpiritTreeGrowth(), H3_RESOLUTION);
    const root = createRoot(container);
    root.render(createElement(TreeSizePreview, { samples }));
    import.meta.hot?.dispose(() => root.unmount());
}
