import type { ApiItinerary } from './types';

export function canDispatch({
    origin,
    destination,
    departure,
    itineraries,
    freeDeposit,
}: {
    origin: string;
    destination: string;
    departure: ApiItinerary | null;
    itineraries: ApiItinerary[];
    freeDeposit: boolean;
}): boolean {
    if (!origin || !destination || origin === destination) {
        return false;
    }

    if (freeDeposit) {
        return departure === null;
    }

    return (
        departure !== null &&
        departure.assignable &&
        departure.legs.length > 0 &&
        itineraries.some(
            (item) => item.uuid === departure.uuid && item.assignable,
        )
    );
}
