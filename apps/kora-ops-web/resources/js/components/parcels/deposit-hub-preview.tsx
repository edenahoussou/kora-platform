import 'leaflet/dist/leaflet.css';
import L from 'leaflet';
import { Scale } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { CountryFlag } from '@/components/parcels/search-select';
import type { DepositHubKind, StopOption } from '@/components/parcels/types';
import { cn } from '@/lib/utils';

export type DepositStop = StopOption & { lines: string[] };

type Props = {
    kind: DepositHubKind;
    counterLabel: string;
    entityName: string;
    city: string | null;
    country: string | null;
    stop: DepositStop | null;
    address: string;
    phone: string;
    hoursWeekday: string;
    hoursWeekend: string;
    enabled: boolean;
    supportsWeighing: boolean;
};

const MAX_LINES = 5;

/** The counter as senders will find it, filled in while the form is typed. */
export function DepositHubPreview({
    kind,
    counterLabel,
    entityName,
    city,
    country,
    stop,
    address,
    phone,
    hoursWeekday,
    hoursWeekend,
    enabled,
    supportsWeighing,
}: Props) {
    // Same fallback as the sender's app: counter name, then stop name.
    const name =
        counterLabel.trim() || stop?.name || entityName || 'Nouveau guichet';
    const latitude = stop?.latitude ?? null;
    const longitude = stop?.longitude ?? null;

    return (
        <aside
            aria-label="Aperçu du guichet"
            className="relative isolate flex shrink-0 flex-col overflow-hidden bg-[#001D4E] text-white lg:min-h-0"
        >
            <div className="absolute inset-x-0 top-0 -z-10 h-full lg:h-64">
                {latitude !== null && longitude !== null ? (
                    <StopMap latitude={latitude} longitude={longitude} />
                ) : (
                    <NetworkDrawing />
                )}
                <div className="absolute inset-0 z-[500] bg-linear-to-b from-[#001D4E]/55 via-[#001D4E]/25 to-[#001D4E]" />
            </div>

            <div className="flex items-center justify-between gap-3 px-6 pt-5 text-xs font-semibold">
                <span className="text-white/85">
                    {kind === 'agency' ? 'Agence KORA' : 'Point partenaire'}
                </span>
                <span className="flex items-center gap-2">
                    <span
                        aria-hidden="true"
                        className={cn(
                            'size-2 rounded-full',
                            enabled ? 'bg-emerald-400' : 'bg-white/40',
                        )}
                    />
                    {enabled ? 'Ouvert aux dépôts' : 'Fermé aux dépôts'}
                </span>
            </div>

            <div className="px-6 pt-5 pb-5 lg:pt-32 lg:pb-6">
                <p className="flex min-h-5 items-center gap-2 text-sm text-white/80">
                    <CountryFlag code={country} />
                    {city ?? 'Ville à définir'}
                </p>
                <p
                    key={name}
                    className="mt-1.5 line-clamp-2 text-2xl leading-tight font-extrabold text-balance motion-safe:animate-in motion-safe:duration-300 motion-safe:fade-in motion-safe:slide-in-from-bottom-1 lg:text-[1.75rem]"
                >
                    {name}
                </p>
                {entityName && entityName !== name && (
                    <p className="mt-1 truncate text-sm text-white/65">
                        {entityName}
                    </p>
                )}
            </div>

            <div className="hidden min-h-0 flex-1 flex-col overflow-y-auto px-6 pb-6 lg:flex">
                <div className="border-t border-white/15 py-4">
                    {stop ? (
                        <>
                            <p className="text-sm">
                                <span className="text-white/65">
                                    Arrêt de bus :{' '}
                                </span>
                                <span className="font-semibold">
                                    {stop.name}
                                </span>
                            </p>
                            {stop.lines.length > 0 && (
                                <ul
                                    aria-label="Lignes à cet arrêt"
                                    className="mt-2.5 flex flex-wrap gap-1.5"
                                >
                                    {stop.lines
                                        .slice(0, MAX_LINES)
                                        .map((line) => (
                                            <li
                                                key={line}
                                                className="rounded-[5px] bg-gold px-1.5 py-0.5 font-mono text-xs font-bold text-[#001D4E]"
                                            >
                                                {line}
                                            </li>
                                        ))}
                                    {stop.lines.length > MAX_LINES && (
                                        <li className="px-1 py-0.5 text-xs text-white/65">
                                            +{stop.lines.length - MAX_LINES}
                                        </li>
                                    )}
                                </ul>
                            )}
                        </>
                    ) : (
                        <p className="text-sm text-white/65">
                            Choisissez un arrêt pour situer le guichet sur la
                            carte.
                        </p>
                    )}
                </div>

                <dl className="border-t border-white/15">
                    <Row label="Adresse" value={address} />
                    <Row label="Téléphone" value={phone} />
                    <Row label="Semaine" value={hoursWeekday} />
                    <Row label="Week-end" value={hoursWeekend} />
                </dl>

                <p
                    className={cn(
                        'mt-auto flex items-center gap-2 pt-4 text-sm',
                        supportsWeighing ? 'text-white/85' : 'text-white/50',
                    )}
                >
                    <Scale aria-hidden="true" className="size-4 text-gold" />
                    {supportsWeighing
                        ? 'Pesée possible sur place'
                        : 'Pas de pesée sur place'}
                </p>
            </div>
        </aside>
    );
}

function Row({ label, value }: { label: string; value: string }) {
    const filled = value.trim() !== '';

    return (
        <div className="grid grid-cols-[5.5rem_1fr] gap-3 border-b border-white/10 py-2.5 text-sm">
            <dt className="text-white/65">{label}</dt>
            <dd
                className={cn(
                    'min-w-0 break-words transition-opacity',
                    filled ? 'font-semibold' : 'text-white/40',
                )}
            >
                {filled ? value : 'À renseigner'}
            </dd>
        </div>
    );
}

function StopMap({
    latitude,
    longitude,
}: {
    latitude: number;
    longitude: number;
}) {
    const containerRef = useRef<HTMLDivElement>(null);
    const mapRef = useRef<L.Map | null>(null);
    const markerRef = useRef<L.CircleMarker | null>(null);

    useEffect(() => {
        if (!containerRef.current) {
            return;
        }

        const map = L.map(containerRef.current, {
            zoomControl: false,
            attributionControl: false,
            dragging: false,
            scrollWheelZoom: false,
            doubleClickZoom: false,
            boxZoom: false,
            keyboard: false,
            touchZoom: false,
        }).setView([0, 0], 15);
        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
        }).addTo(map);
        markerRef.current = L.circleMarker([0, 0], {
            radius: 9,
            fillColor: '#F6B000',
            fillOpacity: 1,
            color: '#FFFFFF',
            weight: 3,
        }).addTo(map);
        mapRef.current = map;

        const observer = new ResizeObserver(() => map.invalidateSize());
        observer.observe(containerRef.current);

        return () => {
            observer.disconnect();
            map.remove();
            mapRef.current = null;
        };
    }, []);

    useEffect(() => {
        mapRef.current?.setView([latitude, longitude], 15, { animate: false });
        markerRef.current?.setLatLng([latitude, longitude]);
    }, [latitude, longitude]);

    return (
        <>
            <div
                ref={containerRef}
                aria-hidden="true"
                className="size-full !bg-[#001D4E] [&_.leaflet-tile-pane]:opacity-70 [&_.leaflet-tile-pane]:[filter:grayscale(1)_invert(1)_contrast(1.1)]"
            />
            <span className="absolute right-2 bottom-1 z-[600] hidden text-[0.625rem] text-white/50 lg:block">
                © OpenStreetMap
            </span>
        </>
    );
}

/** Shown until the stop has a known position. */
function NetworkDrawing() {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 368 256"
            preserveAspectRatio="xMidYMid slice"
            className="size-full"
            fill="none"
            strokeWidth="3"
            strokeLinecap="round"
        >
            <g stroke="#FFFFFF" strokeOpacity="0.16">
                <path d="M-10 60H90L170 140V270" />
                <path d="M60 -10V110L150 200H380" />
                <path d="M380 40H290L230 100V270" />
            </g>
            <path
                d="M-10 130H70L120 80H380"
                stroke="#F6B000"
                strokeOpacity="0.85"
            />
            <g fill="#001D4E" stroke="#FFFFFF" strokeOpacity="0.45">
                <circle cx="60" cy="60" r="5" />
                <circle cx="290" cy="40" r="5" />
                <circle cx="300" cy="200" r="5" />
            </g>
            <circle
                cx="200"
                cy="80"
                r="8"
                fill="#001D4E"
                stroke="#F6B000"
                strokeWidth="4"
            />
        </svg>
    );
}
