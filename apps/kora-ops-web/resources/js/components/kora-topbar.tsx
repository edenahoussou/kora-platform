import { router } from '@inertiajs/react';
import { Menu, Moon, Sun } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { ChristmasMelodyToggle } from '@/components/festive/christmas-melody-toggle';
import { HelpMenu } from '@/components/help-menu';
import { KoraCorridorFlagPicker } from '@/components/kora-corridor-flag-picker';
import { KoraUserMenuContent } from '@/components/kora-user-menu';
import { OpsMenuSearch } from '@/components/ops-menu-search';
import { OpsNotificationDrawer } from '@/components/ops-notification-drawer';
import { PushActivationPrompt } from '@/components/push-activation-prompt';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useAppearance } from '@/hooks/use-appearance';
import { useInitials } from '@/hooks/use-initials';
import type { OpsNavEntry } from '@/hooks/use-ops-navigation';
import {
    listenForOpsPush,
    unregisterOpsPushDevice,
} from '@/lib/firebase-messaging';
import { playOpsAlertHornIfEnabled } from '@/lib/ops-alert-sound';
import { logout } from '@/routes';
import { unreadCount as notificationUnreadCount } from '@/routes/api/v1/notifications';
import type { User } from '@/types';

type Props = {
    navigation: OpsNavEntry[];
    user?: User;
    onMenuClick?: () => void;
};

export function KoraTopbar({ navigation, user, onMenuClick }: Props) {
    const [unreadCount, setUnreadCount] = useState(0);
    const [pushPromptSettled, setPushPromptSettled] = useState(false);
    const settlePushPrompt = useCallback(() => setPushPromptSettled(true), []);
    const { resolvedAppearance, updateAppearance } = useAppearance();

    const refreshUnreadCount = useCallback(async () => {
        try {
            const response = await fetch(notificationUnreadCount.url(), {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            const result = (await response.json()) as {
                data: { unread: number };
            };
            setUnreadCount(result.data.unread);
        } catch {
            // A transient count failure leaves the last known badge in place.
        }
    }, []);

    useEffect(() => {
        const initialRefresh = window.setTimeout(
            () => void refreshUnreadCount(),
            0,
        );
        const timer = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                void refreshUnreadCount();
            }
        }, 30_000);
        const onFocus = () => void refreshUnreadCount();
        const onVisibility = () => {
            if (document.visibilityState === 'visible') {
                void refreshUnreadCount();
            }
        };
        window.addEventListener('focus', onFocus);
        document.addEventListener('visibilitychange', onVisibility);

        return () => {
            window.clearTimeout(initialRefresh);
            window.clearInterval(timer);
            window.removeEventListener('focus', onFocus);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [refreshUnreadCount]);

    useEffect(
        () =>
            listenForOpsPush(() => {
                void refreshUnreadCount();
                playOpsAlertHornIfEnabled();
            }),
        [refreshUnreadCount],
    );

    const handleLogout = async () => {
        try {
            await unregisterOpsPushDevice();
        } catch {
            // La déconnexion aboutit même si le retrait du token échoue.
        }

        router.post(logout().url, {}, { onFinish: () => router.flushAll() });
    };

    const getInitials = useInitials();
    const initials = user ? getInitials(user.name) : 'KO';

    return (
        <header className="kora-topbar sticky top-0 z-30 flex h-[4.75rem] items-center gap-1 border-b border-border bg-background/96 px-2 backdrop-blur-xl min-[400px]:gap-2 sm:gap-4 sm:px-[clamp(1rem,3vw,1.875rem)]">
            {/* Mobile menu toggle */}
            <button
                type="button"
                onClick={onMenuClick}
                className="grid size-[2.625rem] place-items-center rounded-[0.6875rem] border border-border bg-background text-foreground lg:hidden"
                aria-label="Ouvrir la navigation"
            >
                <Menu className="size-5" />
            </button>

            <OpsMenuSearch
                key={user?.uuid}
                navigation={navigation}
                userUuid={user?.uuid}
            />

            <div className="flex-1 md:hidden" />

            {/* Corridor transnational KORA (Bénin · Togo · Ghana · Côte d'Ivoire) */}
            <KoraCorridorFlagPicker />

            <OpsNotificationDrawer
                unreadCount={unreadCount}
                onUnreadCountChange={setUnreadCount}
            />

            <ChristmasMelodyToggle introReady={pushPromptSettled} />
            <PushActivationPrompt onSettled={settlePushPrompt} />

            <HelpMenu />

            {/* Theme toggle */}
            <button
                type="button"
                onClick={() =>
                    updateAppearance(
                        resolvedAppearance === 'dark' ? 'light' : 'dark',
                    )
                }
                className="grid size-[2.625rem] place-items-center rounded-[0.75rem] text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                aria-label={
                    resolvedAppearance === 'dark'
                        ? 'Passer en mode clair'
                        : 'Passer en mode sombre'
                }
            >
                {resolvedAppearance === 'dark' ? (
                    <Sun className="size-5" />
                ) : (
                    <Moon className="size-5" />
                )}
            </button>

            {/* Profile Dropdown KORA OPS unifié */}
            {user && (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <button
                            type="button"
                            className="group flex items-center gap-2.5 rounded-[0.8125rem] p-1 text-left transition-all duration-200 hover:bg-muted/70 focus-visible:ring-2 focus-visible:ring-gold/40 focus-visible:outline-none"
                            data-test="profile-button"
                        >
                            <Avatar className="size-9 rounded-[0.625rem] shadow-xs ring-1 ring-border transition-transform duration-200 group-hover:scale-105">
                                <AvatarImage
                                    src={user.avatar ?? undefined}
                                    alt={user.name}
                                />
                                <AvatarFallback className="rounded-[0.625rem] bg-gold text-[0.75rem] font-black text-[var(--kora)]">
                                    {initials}
                                </AvatarFallback>
                            </Avatar>
                            <span className="hidden sm:block">
                                <strong className="block text-[0.75rem] font-extrabold tracking-tight text-foreground">
                                    {user.name}
                                </strong>
                                <small className="block max-w-[140px] truncate text-[0.625rem] text-muted-foreground">
                                    {user.email}
                                </small>
                            </span>
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="end"
                        sideOffset={8}
                        className="rounded-2xl border-border bg-card p-1.5 shadow-[0_20px_50px_rgba(0,29,78,0.2)]"
                    >
                        <KoraUserMenuContent
                            user={user}
                            onLogout={handleLogout}
                        />
                    </DropdownMenuContent>
                </DropdownMenu>
            )}
        </header>
    );
}
