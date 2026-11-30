import { Link } from 'react-router-dom';
import { useWorldMapController } from '../../context/WorldMapContext';
import type { MouseEvent } from 'react';
import PanelFrame from './PanelFrame';
type TopPanelProps = {
    onLeaveClick: (e: MouseEvent<HTMLAnchorElement>) => void;
};

/** 左上：マップ操作＋各ウィンドウの表示切替。 */
export default function TopPanel({ onLeaveClick }: TopPanelProps) {
    const { ready, zoomIn, zoomOut, resetView } = useWorldMapController();

    return (
        <>
            <ul className="flex justify-center gap-[10px]">
                <li>
                    <Link to="/" className="flex flex-col items-center" onClick={onLeaveClick}>
                        <img className="w-[36px]" src="/assets/images/menu/icon-home.png" />
                    </Link>
                </li>
                <li>
                    <Link to="/" className="flex flex-col items-center" onClick={onLeaveClick}>
                        <img className="w-[36px]" src="/assets/images/menu/icon-user.png" />
                    </Link>
                </li>
            </ul>
        </>
    );
}
