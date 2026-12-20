import {useState} from 'react';

// 村民手帳とミュート一覧で、画像がないときの頭文字も含めて同じ表示にする。
export type Member = {id:number;name:string;text_id:string|null;avatar_url:string|null};
export default function ResidentAvatar({person, size = 'size-9'}:{person:Member; size?: 'size-9' | 'size-13.5'}) {
    const [failed,setFailed]=useState(false);
    return <span aria-hidden="true" className={`inline-grid ${size} shrink-0 place-items-center overflow-hidden rounded-full border border-amber-200 bg-[#e6ebd9]`}>
        {person.avatar_url && !failed ? <img className="size-full object-cover" src={person.avatar_url} alt="" onError={()=>setFailed(true)}/> : Array.from(person.name)[0]}
    </span>;
}
