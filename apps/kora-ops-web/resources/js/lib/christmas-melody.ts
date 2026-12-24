/**
 * « Jingle Bells » (James Pierpont, 1857, domaine public) joué au piano doux
 * sur un « ding dong » discret. Tout est synthétisé : aucun fichier audio.
 */

const BEAT = 0.56;

/** Refrain : [note MIDI, durée en temps]. */
const MELODY: ReadonlyArray<readonly [number, number]> = [
    [76, 1],
    [76, 1],
    [76, 2],
    [76, 1],
    [76, 1],
    [76, 2],
    [76, 1],
    [79, 1],
    [72, 1.5],
    [74, 0.5],
    [76, 4],
    [77, 1],
    [77, 1],
    [77, 1.5],
    [77, 0.5],
    [77, 1],
    [76, 1],
    [76, 1],
    [76, 0.5],
    [76, 0.5],
    [79, 1],
    [79, 1],
    [77, 1],
    [74, 1],
    [72, 4],
];

/** Une paire « ding, dong » par mesure, accordée à l'harmonie. */
const DING_DONG: ReadonlyArray<readonly [number, number]> = [
    [67, 60],
    [67, 60],
    [67, 60],
    [67, 60],
    [69, 65],
    [67, 60],
    [71, 67],
    [67, 60],
];

const PIANO = [
    { ratio: 1, gain: 1, decay: 1.9 },
    { ratio: 2.001, gain: 0.3, decay: 1.2 },
    { ratio: 3.004, gain: 0.1, decay: 0.7 },
    { ratio: 4.01, gain: 0.04, decay: 0.4 },
] as const;

const BELL = [
    { ratio: 1, gain: 1, decay: 2.6 },
    { ratio: 2.76, gain: 0.22, decay: 1.3 },
    { ratio: 5.4, gain: 0.06, decay: 0.5 },
] as const;

export const CHRISTMAS_MELODY_SECONDS = DING_DONG.length * 4 * BEAT + 2;

type Partial = { ratio: number; gain: number; decay: number };

function strike(
    context: BaseAudioContext,
    output: AudioNode,
    partials: readonly Partial[],
    note: number,
    at: number,
    volume: number,
): void {
    const frequency = 440 * 2 ** ((note - 69) / 12);

    for (const { ratio, gain, decay } of partials) {
        const oscillator = context.createOscillator();
        const envelope = context.createGain();
        oscillator.frequency.value = frequency * ratio;
        envelope.gain.setValueAtTime(0, at);
        envelope.gain.linearRampToValueAtTime(volume * gain, at + 0.012);
        envelope.gain.exponentialRampToValueAtTime(0.0001, at + decay);
        oscillator.connect(envelope).connect(output);
        oscillator.start(at);
        oscillator.stop(at + decay);
    }
}

/** Programme la mélodie dans `context` et rend le volume général. */
export function scheduleChristmasMelody(context: BaseAudioContext): GainNode {
    const master = context.createGain();
    const warmth = context.createBiquadFilter();
    const echo = context.createDelay(1);
    const echoLevel = context.createGain();
    const start = context.currentTime + 0.1;

    master.gain.value = 0.5;
    warmth.type = 'lowpass';
    warmth.frequency.value = 2600;
    echo.delayTime.value = 0.19;
    echoLevel.gain.value = 0.22;
    warmth.connect(master).connect(context.destination);
    warmth.connect(echo).connect(echoLevel);
    echoLevel.connect(echo);
    echoLevel.connect(master);

    let beat = 0;

    for (const [note, beats] of MELODY) {
        strike(context, warmth, PIANO, note, start + beat * BEAT, 0.2);
        beat += beats;
    }

    DING_DONG.forEach(([ding, dong], bar) => {
        const at = start + bar * 4 * BEAT;
        strike(context, warmth, BELL, ding, at, 0.09);
        strike(context, warmth, BELL, dong, at + 2 * BEAT, 0.09);
    });

    return master;
}

let stopCurrent: (() => void) | null = null;

export function stopChristmasMelody(): void {
    stopCurrent?.();
}

export async function playChristmasMelody(): Promise<void> {
    stopChristmasMelody();

    const context = new AudioContext();
    const master = scheduleChristmasMelody(context);
    const end = window.setTimeout(
        () => stopCurrent === stop && stop(),
        CHRISTMAS_MELODY_SECONDS * 1000,
    );

    function stop() {
        window.clearTimeout(end);
        stopCurrent = null;
        master.gain.setTargetAtTime(0, context.currentTime, 0.08);
        window.setTimeout(() => void context.close(), 400);
    }

    stopCurrent = stop;
    await context.resume();
}
