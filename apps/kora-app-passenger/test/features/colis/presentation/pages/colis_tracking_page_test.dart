// « Détails et suivi en direct » — écran 11.
//
// L'écran lisait une simulation dès qu'on l'ouvrait sur une référence :
// on y voyait les jalons, le numéro de car et le guichet d'un colis de
// démonstration, après un vrai paiement. Ces tests tiennent les deux
// règles qui l'en empêchent : ce qui s'affiche vient du serveur, et les
// gestes réservés au titulaire n'apparaissent que pour lui.

import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_document.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_tracking.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_document_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_parcel_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_share_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_tracking_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_tracking_page.dart';

/// Le serveur de ces tests : il compte ce qu'on lui demande, pour que
/// l'écran ne puisse pas afficher ce qu'il n'a pas lu.
///
/// `noSuchMethod` couvre les douze autres méthodes du contrat et fait
/// échouer bruyamment tout appel inattendu.
class _Server implements ColisRepository {
  _Server({this.tracked, this.held});

  final ColisTracking? tracked;
  final ColisParcel? held;

  var trackingCalls = 0;
  var parcelCalls = 0;
  var shareCalls = 0;
  final documentKinds = <String>[];

  @override
  Future<Either<Failure, ColisTracking>> tracking(String reference) async {
    trackingCalls++;

    return tracked == null
        ? const Left(ServerFailure('Référence inconnue.'))
        : Right(tracked!);
  }

  @override
  Future<Either<Failure, ColisParcel>> parcel(String uuid) async {
    parcelCalls++;

    return held == null
        ? const Left(ServerFailure('Colis introuvable.'))
        : Right(held!);
  }

  @override
  Future<Either<Failure, ColisDocument>> document(
    String parcelUuid, {
    required String kind,
  }) async {
    documentKinds.add(kind);

    return Right(
      ColisDocument(
        kind: kind,
        reference: 'KC-20261206-00042',
        qrPayload: 'https://staging.kora.test/api/v1/parcels/tracking/'
            'KC-20261206-00042',
      ),
    );
  }

  @override
  Future<Either<Failure, String>> share(String parcelUuid) async {
    shareCalls++;

    return const Right('https://staging.kora.test/api/v1/parcels/shared/abc');
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

ColisTracking _tracking({String status = 'in_transit'}) => ColisTracking(
  reference: 'KC-20261206-00042',
  status: status,
  origin: 'Cotonou',
  destination: 'Parakou',
  weightGrams: 5200,
  timeline: [
    ColisTrackingEvent(
      kind: 'registered',
      observedAt: DateTime(2026, 12, 6, 9, 15),
      city: 'Cotonou',
    ),
  ],
);

const _parcel = ColisParcel(
  uuid: '00000000-0000-4000-8000-000000000010',
  status: 'in_transit',
  weightGrams: 5200,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  reference: 'KC-20261206-00042',
  recipientName: 'Adjo HOUNKPATIN',
);

void main() {
  setUpAll(AppLocalization.preloadAll);

  tearDown(getIt.reset);

  void register(_Server server) {
    getIt
      ..registerFactory<ColisTrackingCubit>(() => ColisTrackingCubit(server))
      ..registerFactory<ColisParcelCubit>(() => ColisParcelCubit(server))
      ..registerFactory<ColisDocumentCubit>(() => ColisDocumentCubit(server))
      ..registerFactory<ColisShareCubit>(() => ColisShareCubit(server));
  }

  Future<void> pump(WidgetTester tester, ColisTrackingPage page) async {
    tester.view.physicalSize = const Size(390 * 3, 2400 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        locale: const Locale('fr', 'FR'),
        supportedLocales: const [Locale('fr', 'FR')],
        localizationsDelegates: const [
          AppLocalization.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        home: page,
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('une référence seule est lue sur le serveur', (tester) async {
    final server = _Server(tracked: _tracking());
    register(server);

    await pump(
      tester,
      const ColisTrackingPage(reference: 'KC-20261206-00042'),
    );

    // C'est le manque que signalait la recette : l'écran s'ouvrait sans
    // rien demander, et affichait un colis de démonstration.
    expect(server.trackingCalls, 1);
    expect(find.text('KC-20261206-00042'), findsOneWidget);
    expect(find.text('Cotonou → Parakou'), findsOneWidget);
    expect(find.text('5.2 kg'), findsOneWidget);
  });

  testWidgets('une référence inconnue le dit, et laisse réessayer', (
    tester,
  ) async {
    final server = _Server();
    register(server);

    await pump(tester, const ColisTrackingPage(reference: 'KC-20261206-00000'));

    expect(find.text('Référence inconnue.'), findsOneWidget);
    expect(find.text('Réessayer'), findsOneWidget);

    await tester.tap(find.text('Réessayer'));
    await tester.pumpAndSettle();

    expect(server.trackingCalls, 2);
  });

  testWidgets('sans UUID, aucun geste réservé au titulaire', (tester) async {
    final server = _Server(tracked: _tracking());
    register(server);

    await pump(tester, ColisTrackingPage(tracking: _tracking()));

    // Le suivi est fourni : rien à redemander à une route limitée.
    expect(server.trackingCalls, 0);
    // Un tiers qui suit par référence n'a aucun droit sur l'envoi :
    // lui proposer l'étiquette lui ferait croire le contraire.
    expect(find.textContaining('étiquette'), findsNothing);
    expect(find.textContaining('Partager le suivi'), findsNothing);
    expect(find.text('Adjo HOUNKPATIN'), findsNothing);
  });

  testWidgets('avec l’UUID, le titulaire voit son colis et ses documents', (
    tester,
  ) async {
    final server = _Server(tracked: _tracking(), held: _parcel);
    register(server);

    await pump(
      tester,
      ColisTrackingPage(
        tracking: _tracking(),
        parcelUuid: _parcel.uuid,
      ),
    );

    // Le détail du colis porte ce que le suivi public taira toujours.
    expect(server.parcelCalls, 1);
    expect(find.text('Adjo HOUNKPATIN'), findsOneWidget);

    final label = find.textContaining('étiquette');
    expect(label, findsOneWidget);

    await tester.tap(label);
    await tester.pumpAndSettle();

    expect(server.documentKinds, ['label']);
    expect(find.text('Étiquette et QR de dépôt'), findsOneWidget);
  });

  testWidgets('le partage demande au serveur un lien révocable', (
    tester,
  ) async {
    final server = _Server(tracked: _tracking(), held: _parcel);
    register(server);

    await pump(
      tester,
      ColisTrackingPage(tracking: _tracking(), parcelUuid: _parcel.uuid),
    );

    await tester.tap(find.textContaining('Partager le suivi'));
    await tester.pumpAndSettle();

    // L'app ne compose pas cette adresse : un lien bâti sur la
    // référence serait public et non révocable.
    expect(server.shareCalls, 1);
    expect(
      find.text('https://staging.kora.test/api/v1/parcels/shared/abc'),
      findsOneWidget,
    );
    expect(find.text('Couper le lien de suivi'), findsOneWidget);
  });

  testWidgets('le colis disponible ouvre le guichet de retrait', (
    tester,
  ) async {
    final server = _Server(tracked: _tracking(status: 'available'));
    register(server);

    await pump(
      tester,
      ColisTrackingPage(tracking: _tracking(status: 'available')),
    );

    expect(find.text('Voir le guichet de retrait'), findsOneWidget);
  });
}
