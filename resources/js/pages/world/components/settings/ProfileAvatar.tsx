import axios from 'axios';
import ThumbnailEditor from '@/components/ThumbnailEditor';
import {useInitialDataStore, useUser} from '@/stores/useInitialDataStore';

export default function ProfileAvatar() {
    const user = useUser();
    const setInitialData = useInitialDataStore(s => s.setInitialData);
    async function saveImage(image: Blob | null) {
        const url = '/api/world/settings/profile/avatar';
        if (image === null) {
            setInitialData((await axios.delete(url)).data);
            return;
        }
        const form = new FormData();
        form.append('avatar', image, 'avatar.png');
        setInitialData((await axios.post(url, form)).data);
    }
    return <ThumbnailEditor label="プロフィール画像" src={user.avatar_url} removable={user.has_custom_avatar} round saveImage={saveImage}/>;
}
