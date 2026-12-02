import type { SVGProps } from 'react';

export default function GuideIcon(props: SVGProps<SVGSVGElement>) {
    return (
        <svg xmlns="http://www.w3.org/2000/svg" width="24" height="24" viewBox="0 0 24 24"
            fill="none" aria-hidden="true" {...props}>
            <circle cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="1.5" />
            <path d="M9 8.5a3 3 0 1 1 5.1 2.14C12.8 11.7 12 12.2 12 14"
                stroke="currentColor" strokeWidth="1.6" strokeLinecap="round" strokeLinejoin="round" />
            <circle cx="12" cy="17.5" r="0.95" fill="currentColor" />
        </svg>
    );
}
