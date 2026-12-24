import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/errors/failures.dart';
import 'package:kora_ops_mobile/core/result/result.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_direction.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_outcome.dart';
import 'package:kora_ops_mobile/features/parcels/domain/entities/parcel_scan_status.dart';
import 'package:kora_ops_mobile/features/parcels/domain/repositories/parcel_repository.dart';
import 'package:kora_ops_mobile/features/parcels/domain/usecases/extract_parcel_reference.dart';
import 'package:kora_ops_mobile/features/parcels/presentation/cubit/scan_parcel_cubit.dart';
import 'package:kora_ops_mobile/features/printing/domain/usecases/scan_barcode.dart';
import 'package:mocktail/mocktail.dart';

class _MockScanBarcode extends Mock implements ScanBarcode {}

class _MockParcelRepository extends Mock implements ParcelRepository {}

void main() {
  late _MockScanBarcode scanBarcode;
  late _MockParcelRepository repository;

  setUpAll(() => registerFallbackValue(ParcelScanDirection.load));

  ScanParcelCubit build() => ScanParcelCubit(
    scanBarcode: scanBarcode,
    extractReference: const ExtractParcelReference(),
    repository: repository,
  );

  Future<void> scan(ScanParcelCubit cubit) => cubit.scan(
    departureUuid: 'dep-1',
    stopUuid: 'stop-1',
    direction: ParcelScanDirection.load,
  );

  setUp(() {
    scanBarcode = _MockScanBarcode();
    repository = _MockParcelRepository();
  });

  test('QR de billet : refusé sur place, aucun appel réseau', () async {
    when(() => scanBarcode(caption: any(named: 'caption'))).thenAnswer(
      (_) async => const Result<String>.success('ticket.payload.signed'),
    );

    final ScanParcelCubit cubit = build();
    await scan(cubit);

    expect(cubit.state.status, ScanParcelStatus.result);
    expect(cubit.state.refusalMessage, isNotNull);
    expect(cubit.state.outcome, isNull);
    verifyNever(
      () => repository.recordScan(
        departureUuid: any(named: 'departureUuid'),
        reference: any(named: 'reference'),
        stopUuid: any(named: 'stopUuid'),
        direction: any(named: 'direction'),
      ),
    );
    await cubit.close();
  });

  test('échec du lecteur : message d\'erreur, pas d\'enregistrement', () async {
    when(() => scanBarcode(caption: any(named: 'caption'))).thenAnswer(
      (_) async => const Result<String>.failure(HardwareFailure('x')),
    );

    final ScanParcelCubit cubit = build();
    await scan(cubit);

    expect(cubit.state.errorMessage, isNotNull);
    verifyNever(
      () => repository.recordScan(
        departureUuid: any(named: 'departureUuid'),
        reference: any(named: 'reference'),
        stopUuid: any(named: 'stopUuid'),
        direction: any(named: 'direction'),
      ),
    );
    await cubit.close();
  });

  test('bordereau valide : extrait la référence et enregistre', () async {
    when(() => scanBarcode(caption: any(named: 'caption'))).thenAnswer(
      (_) async => const Result<String>.success(
        'https://staging.koraexpress.app/api/v1/parcels/tracking/'
        'KC-20261222-38616',
      ),
    );
    when(
      () => repository.recordScan(
        departureUuid: any(named: 'departureUuid'),
        reference: any(named: 'reference'),
        stopUuid: any(named: 'stopUuid'),
        direction: any(named: 'direction'),
      ),
    ).thenAnswer(
      (_) async => const ParcelScanOutcome(
        kind: ParcelScanOutcomeKind.accepted,
        reference: 'KC-20261222-38616',
        status: ParcelScanStatus.loaded,
        message: 'Colis chargé en soute.',
      ),
    );

    final ScanParcelCubit cubit = build();
    await scan(cubit);

    expect(cubit.state.outcome?.kind, ParcelScanOutcomeKind.accepted);
    verify(
      () => repository.recordScan(
        departureUuid: 'dep-1',
        reference: 'KC-20261222-38616',
        stopUuid: 'stop-1',
        direction: ParcelScanDirection.load,
      ),
    ).called(1);
    await cubit.close();
  });
}
