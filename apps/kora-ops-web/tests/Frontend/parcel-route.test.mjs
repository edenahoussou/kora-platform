import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import ts from 'typescript';

const source = readFileSync(
    new URL(
        '../../resources/js/components/parcel-guichet/route-choice.ts',
        import.meta.url,
    ),
    'utf8',
);
const { outputText } = ts.transpileModule(source, {
    compilerOptions: {
        module: ts.ModuleKind.ESNext,
        target: ts.ScriptTarget.ES2022,
    },
});
const { canDispatch } = await import(
    `data:text/javascript;base64,${Buffer.from(outputText).toString('base64')}`
);
const trip = {
    uuid: 'trip',
    assignable: true,
    legs: [{ departure_uuid: 'a' }],
};
const ready = {
    origin: 'a',
    destination: 'b',
    itineraries: [trip],
    departure: trip,
    freeDeposit: false,
};
test('accepts a current departure or an explicit unassigned deposit', () => {
    assert.ok(canDispatch(ready));
    assert.ok(
        canDispatch({
            ...ready,
            departure: null,
            freeDeposit: true,
            itineraries: [],
        }),
    );
});
test('rejects missing, ambiguous, stale or unavailable departures', () => {
    for (const change of [
        { departure: null },
        { freeDeposit: true },
        { itineraries: [] },
        { itineraries: [{ ...trip, assignable: false }] },
        { departure: { ...trip, legs: [] } },
        { destination: 'a' },
        { destination: '' },
        { origin: '' },
    ]) {
        assert.equal(canDispatch({ ...ready, ...change }), false);
    }
});
