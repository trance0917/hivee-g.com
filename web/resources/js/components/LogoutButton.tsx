import type {ReactNode} from 'react';

export default function LogoutButton({className, children}: {className: string; children: ReactNode}) {
    return <form method="post" action="/logout">
        <input type="hidden" name="_token" value={document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''}/>
        <button type="submit" className={className}>{children}</button>
    </form>;
}
