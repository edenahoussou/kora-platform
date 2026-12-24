import { router, usePage } from '@inertiajs/react';
import { BellRing, Info } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import ProfilePreferenceController from '@/actions/App/Http/Controllers/Settings/ProfilePreferenceController';
import { PanelAlert } from '@/components/panel-alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    isOpsWebPushConfigured,
    resumeOpsWebPush,
    useOpsWebPush,
} from '@/hooks/use-ops-web-push';
import { usePermissions } from '@/hooks/use-permissions';
import {
    isOpsWebPushSupported,
    readOpsNotificationPermission,
} from '@/lib/firebase-messaging';
import {
    playOpsAlertHorn,
    setOpsAlertSoundEnabled,
} from '@/lib/ops-alert-sound';
import { isQuietPage } from '@/lib/quiet-pages';

const SNOOZED_UNTIL_KEY = 'kora-push-prompt-snoozed-until';
const SNOOZE_MS = 24 * 60 * 60 * 1000;

function isSnoozed(): boolean {
    try {
        return (
            Number(window.localStorage.getItem(SNOOZED_UNTIL_KEY) ?? 0) >
            Date.now()
        );
    } catch {
        return false;
    }
}

function snooze(): void {
    try {
        window.localStorage.setItem(
            SNOOZED_UNTIL_KEY,
            String(Date.now() + SNOOZE_MS),
        );
    } catch {
        // Without storage the prompt simply returns on the next load.
    }
}

type PushActivationPromptProps = {
    /** Called once the prompt is closed, or turns out not to be needed. */
    onSettled: () => void;
};

/**
 * Invites staff to turn on browser notifications, sound included, when this
 * browser has never been asked. The browser's own dialog needs a click, hence
 * the button. Someone who turned them off in their preferences is left alone.
 */
export function PushActivationPrompt({ onSettled }: PushActivationPromptProps) {
    const { url, props } = usePage();
    const { can } = usePermissions();
    const push = useOpsWebPush(false);
    const [open, setOpen] = useState(false);
    const [working, setWorking] = useState(false);
    const [attempted, setAttempted] = useState(false);
    const wantsPush = props.auth.user?.pushNotifications === true;
    const eligible = can('notifications.view') && !isQuietPage(url);

    useEffect(() => {
        let cancelled = false;

        const decide = async (): Promise<boolean> => {
            if (!eligible || !isOpsWebPushSupported()) {
                return false;
            }

            const permission = readOpsNotificationPermission();

            if (permission === 'granted' && wantsPush) {
                await resumeOpsWebPush();
            }

            return (
                permission === 'default' &&
                !isSnoozed() &&
                (await isOpsWebPushConfigured())
            );
        };

        void decide()
            .catch(() => false)
            .then((needed) => {
                if (cancelled) {
                    return;
                }

                if (needed) {
                    setOpen(true);
                } else {
                    onSettled();
                }
            });

        return () => {
            cancelled = true;
        };
    }, [eligible, wantsPush, onSettled]);

    const close = () => {
        setOpen(false);
        onSettled();
    };

    const activate = async () => {
        setWorking(true);
        const enabled = await push.enable();
        setWorking(false);
        setAttempted(true);

        if (!enabled) {
            return;
        }

        setOpsAlertSoundEnabled(true);
        playOpsAlertHorn();
        close();
        router.put(
            ProfilePreferenceController.update.url(),
            { push_notifications: true },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () =>
                    toast.success('Notifications et son activés sur ce poste.'),
            },
        );
    };

    const later = () => {
        snooze();
        close();
    };

    return (
        <Dialog open={open} onOpenChange={(next) => !next && later()}>
            <DialogContent className="rounded-2xl sm:max-w-md">
                <DialogHeader className="items-center text-center sm:text-center">
                    <span className="mb-2 grid size-14 place-items-center rounded-2xl bg-gold text-[var(--kora)]">
                        <BellRing className="size-7" />
                    </span>
                    <DialogTitle className="text-xl">
                        Ne manquez aucune alerte
                    </DialogTitle>
                    <DialogDescription className="leading-relaxed">
                        Recevez les alertes KORA sur ce poste avec un signal
                        sonore, même quand vous travaillez dans une autre
                        fenêtre. Votre navigateur vous demandera de confirmer.
                    </DialogDescription>
                </DialogHeader>
                {attempted && !working && (
                    <PanelAlert tone="warning" icon={Info}>
                        {push.status === 'permission-denied'
                            ? 'Le navigateur bloque les notifications. Autorisez-les via l’icône à gauche de l’adresse, puis rechargez la page.'
                            : 'L’activation n’a pas abouti. Réessayez, ou plus tard depuis Mon profil > Préférences.'}
                    </PanelAlert>
                )}
                <DialogFooter className="sm:justify-center">
                    <Button variant="outline" onClick={later}>
                        Plus tard
                    </Button>
                    <Button
                        onClick={() => void activate()}
                        disabled={
                            working || push.status === 'permission-denied'
                        }
                    >
                        {working ? 'Activation…' : 'Activer les notifications'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
