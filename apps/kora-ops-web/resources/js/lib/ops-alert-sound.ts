/**
 * Klaxon d'alerte au premier plan : « Bus horns » (CC0) versionné dans
 * public/audio. En arrière-plan, le son reste celui du navigateur et de l'OS.
 */

const SOUND_URL = '/audio/notification-bus-horn.mp3';
const SOUND_PREFERENCE_KEY = 'kora-ops-web-push-sound';

let audio: HTMLAudioElement | null = null;

function resolveAudio(): HTMLAudioElement | null {
    if (typeof window === 'undefined') {
        return null;
    }

    audio ??= new Audio(SOUND_URL);
    audio.preload = 'auto';

    return audio;
}

export function isOpsAlertSoundEnabled(): boolean {
    try {
        return window.localStorage.getItem(SOUND_PREFERENCE_KEY) === 'true';
    } catch {
        return false;
    }
}

export function setOpsAlertSoundEnabled(enabled: boolean): void {
    try {
        window.localStorage.setItem(
            SOUND_PREFERENCE_KEY,
            enabled ? 'true' : 'false',
        );
    } catch {
        // Le réglage local reste facultatif : l'alerte visuelle fonctionne toujours.
    }
}

/** Rejoue le klaxon depuis le début ; un échec d'autoplay reste silencieux. */
export function playOpsAlertHorn(): void {
    const element = resolveAudio();

    if (element === null) {
        return;
    }

    try {
        element.currentTime = 0;
    } catch {
        // Le média n'est pas encore prêt : play() charge et démarre quand même.
    }

    void element.play().catch(() => undefined);
}

/** Utilisé par l'écoute push permanente : joue le son seulement s'il est activé. */
export function playOpsAlertHornIfEnabled(): void {
    if (isOpsAlertSoundEnabled()) {
        playOpsAlertHorn();
    }
}
