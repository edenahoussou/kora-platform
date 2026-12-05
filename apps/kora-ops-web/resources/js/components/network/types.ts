export type PhysicalStopRecord = {
    uuid: string;
    code: string;
    name: string;
    city: string;
    country: string;
    latitude: number | null;
    longitude: number | null;
    lines: string[];
};

export type LineStopRecord = {
    uuid: string;
    name: string;
    city: string;
    country: string;
    stopOrder: number;
    kmFromOrigin: number;
    legDistanceKm?: number;
    latitude: number | null;
    longitude: number | null;
    status: 'active' | 'draft' | 'archived';
    physicalStopUuid?: string | null;
};

export type LineFareCoverage = {
    key: string;
    origin: string;
    destination: string;
    direction: 'outbound' | 'return';
    serviceClass: string | null;
    status: 'current' | 'future' | 'draft' | 'expired' | 'missing';
    amount: number | null;
    currency: string | null;
};

export type LineRecord = {
    uuid: string;
    code: string;
    name: string;
    type: 'nationale' | 'internationale';
    bidirectional: boolean;
    itinerary: string;
    originCity: string;
    destinationCity: string;
    stopsCount: number;
    activeStopsCount: number;
    segmentsCount: number;
    departuresCount?: number;
    hasDepartures?: boolean;
    distanceKm: number | null;
    estimatedDurationMinutes: number | null;
    status: 'active' | 'draft' | 'archived';
    countriesCrossed: string[];
    stops: LineStopRecord[];
    fareCoverage: LineFareCoverage[];
    updatedAt: string | null;
};
