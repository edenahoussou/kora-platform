import { cn } from '@/lib/utils';

/** The present carried by the KORA bus at Christmas. */
export function FestiveGift({ className }: { className?: string }) {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 20 20"
            className={cn('pointer-events-none', className)}
        >
            <path
                d="M10 6C7 6 4.6 4.9 5.2 3.1 5.9 1.2 9 2.4 10 6Zm0 0c3 0 5.4-1.1 4.8-2.9C14.1 1.2 11 2.4 10 6Z"
                fill="none"
                stroke="#f7c84a"
                strokeWidth="1.5"
            />
            <rect x="3" y="9" width="14" height="10" rx="1.2" fill="#c62f3b" />
            <rect x="2" y="6" width="16" height="4" rx="1" fill="#dd4350" />
            <path d="M8.6 6h2.8v13H8.6z" fill="#f7c84a" />
        </svg>
    );
}
