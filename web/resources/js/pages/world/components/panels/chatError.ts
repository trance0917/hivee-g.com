import axios from 'axios';

export function chatError(error: unknown): string {
    if (axios.isAxiosError(error)) {
        const errors = error.response?.data?.errors ?? {};
        const first = Object.values(errors).find(Array.isArray)?.[0];
        if (typeof first === 'string') return first;
        if (error.response?.status === 401) return 'ログインしてください。';
        if (error.response?.status === 429) return '少し時間をおいてからお試しください。';
    }
    return '通信エラーが発生しました。';
}
