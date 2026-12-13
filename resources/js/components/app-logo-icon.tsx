import type { SVGAttributes } from 'react';

// The Locally mark: a string between brackets. Strokes follow currentColor.
export default function AppLogoIcon(props: SVGAttributes<SVGElement>) {
    return (
        <svg
            {...props}
            viewBox="0 0 24 24"
            xmlns="http://www.w3.org/2000/svg"
            stroke="currentColor"
            strokeWidth={2}
            strokeLinecap="round"
            strokeLinejoin="round"
        >
            <path fill="none" d="M7.5 3.5h-3v17h3" />
            <path fill="none" d="M16.5 3.5h3v17h-3" />
            <path fill="none" d="M9.5 8.5h5" />
            <path fill="none" d="M9.5 12h3" />
            <path fill="none" d="M9.5 15.5h5" />
        </svg>
    );
}
