// 3D描画の内部オブジェクトをReact側に持ち出さず、終了時の解放はsignalに集約する。
export function renderTreePortrait(
    canvas: HTMLCanvasElement, url: string, signal: AbortSignal, onReady: () => void, onError: () => void,
): Promise<void>;
