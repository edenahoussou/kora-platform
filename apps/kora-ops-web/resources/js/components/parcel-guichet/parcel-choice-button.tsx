import type { ComponentProps } from 'react';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';

export function ParcelChoiceButton({
    hint,
    ...props
}: ComponentProps<'button'> & { hint: string }) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                <button type="button" {...props} />
            </TooltipTrigger>
            <TooltipContent>{hint}</TooltipContent>
        </Tooltip>
    );
}
