import { usePage } from '@inertiajs/react';
import { Music, VolumeX } from 'lucide-react';
import { useEffect, useState } from 'react';
import { OnboardingTour } from '@/components/onboarding/onboarding-tour';
import type { OnboardingStep } from '@/components/onboarding/onboarding-tour';
import { useOnboarding } from '@/hooks/use-onboarding';
import {
    playChristmasMelody,
    stopChristmasMelody,
} from '@/lib/christmas-melody';
import { isQuietPage } from '@/lib/quiet-pages';
import { cn } from '@/lib/utils';

const ENABLED_KEY = 'kora-christmas-melody';
const LAST_PLAYED_KEY = 'kora-christmas-melody-last-played';
const REPLAY_AFTER_MS = 60 * 60 * 1000;
const CHECK_EVERY_MS = 60 * 1000;

// Landing pages only: several other screens open a guided tour of their own.
const INTRO_PAGES = /^\/(dashboard|kora-points|company-portal)/;

const INTRO_STEPS: OnboardingStep[] = [
    {
        target: '[data-onboarding="christmas-melody"]',
        title: 'Un peu de musique pour Noël',
        body: 'Une courte mélodie accompagne les fêtes, au plus une fois par heure et jamais pendant une vente. Cliquez sur cette icône pour la couper ou la remettre.',
        side: 'bottom',
    },
];

function read(key: string): string | null {
    try {
        return window.localStorage.getItem(key);
    } catch {
        return null;
    }
}

function write(key: string, value: string): void {
    try {
        window.localStorage.setItem(key, value);
    } catch {
        // Without storage the choice only lasts for the visit.
    }
}

function play(): void {
    // Shared by every tab, so only one of them plays each hour.
    write(LAST_PLAYED_KEY, String(Date.now()));
    void playChristmasMelody().catch(() => undefined);
}

function playIfDue(): void {
    const elapsed = Date.now() - Number(read(LAST_PLAYED_KEY) ?? 0);

    if (
        elapsed >= REPLAY_AFTER_MS &&
        document.visibilityState === 'visible' &&
        // Browsers mute audio until the page has been clicked or typed in.
        navigator.userActivation?.hasBeenActive !== false
    ) {
        play();
    }
}

type ChristmasMelodyToggleProps = {
    /** False while another popup has the user's attention. */
    introReady: boolean;
};

/** On by default: starts as soon as the browser allows, then hourly at most. */
export function ChristmasMelodyToggle({
    introReady,
}: ChristmasMelodyToggleProps) {
    const { url, props } = usePage();
    const season = props.festiveSeason?.key;
    const available = season === 'christmas' || season === 'holidays';
    const quiet = isQuietPage(url);
    const [enabled, setEnabled] = useState(
        () => typeof window !== 'undefined' && read(ENABLED_KEY) !== 'false',
    );
    const intro = useOnboarding('christmas-melody');
    const { shouldAutoStart, start } = intro;
    const showIntro =
        available && enabled && introReady && INTRO_PAGES.test(url);

    useEffect(() => {
        if (quiet) {
            stopChristmasMelody();
        }

        if (!available || !enabled || quiet) {
            return;
        }

        playIfDue();
        const timer = window.setInterval(playIfDue, CHECK_EVERY_MS);
        window.addEventListener('click', playIfDue);
        window.addEventListener('keydown', playIfDue);

        return () => {
            window.clearInterval(timer);
            window.removeEventListener('click', playIfDue);
            window.removeEventListener('keydown', playIfDue);
        };
    }, [available, enabled, quiet]);

    useEffect(() => {
        if (!showIntro || !shouldAutoStart) {
            return;
        }

        const timer = window.setTimeout(start, 600);

        return () => window.clearTimeout(timer);
    }, [showIntro, shouldAutoStart, start]);

    if (!available || quiet) {
        return null;
    }

    const toggle = () => {
        const next = !enabled;
        setEnabled(next);
        write(ENABLED_KEY, String(next));

        if (next) {
            play();
        } else {
            stopChristmasMelody();
        }
    };

    const label = enabled
        ? 'Couper la mélodie de Noël'
        : 'Activer la mélodie de Noël';

    return (
        <>
            <button
                type="button"
                onClick={(event) => {
                    // Keeps this very click from starting what it turns off.
                    event.nativeEvent.stopImmediatePropagation();
                    toggle();
                }}
                data-onboarding="christmas-melody"
                aria-pressed={enabled}
                aria-label={label}
                title={label}
                className={cn(
                    'grid size-[2.625rem] shrink-0 place-items-center rounded-[0.75rem] transition-colors hover:bg-muted',
                    enabled
                        ? 'bg-gold/15 text-foreground'
                        : 'text-muted-foreground hover:text-foreground',
                )}
            >
                {enabled ? (
                    <Music className="size-5" />
                ) : (
                    <VolumeX className="size-5" />
                )}
            </button>
            <OnboardingTour
                steps={INTRO_STEPS}
                isActive={intro.isActive && showIntro}
                onComplete={intro.complete}
                onDismiss={intro.dismiss}
            />
        </>
    );
}
