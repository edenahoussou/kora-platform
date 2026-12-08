// « Signalement d'incident » — l'écran qui ouvre un dossier.
//
// L'écran travaillait sur une simulation : il affichait le colis d'une
// démonstration, et composait lui-même un numéro de dossier au moment
// de l'envoi. Rien ne partait, et le numéro ne désignait rien chez
// personne. Ces tests tiennent ce qui l'en empêche : le colis vient de
// l'appelant, la déclaration part à `POST parcels/{uuid}/incidents`, et
// le numéro affiché est celui du serveur.

import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_incident_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_incident_page.dart';

/// Ce que le serveur a reçu, et ce qu'il a répondu.
class _Server implements ColisRepository {
  _Server({this.opened = '00000000-0000-4000-8000-000000000030'});

  /// Le dossier rendu, ou `null` pour un refus.
  final String? opened;

  final List<Map<String, String?>> reports = [];

  @override
  Future<Either<Failure, String>> reportIncident({
    required String parcelUuid,
    required String kind,
    required String description,
    String? idempotencyKey,
  }) async {
    reports.add({
      'parcel': parcelUuid,
      'kind': kind,
      'description': description,
      'key': idempotencyKey,
    });

    return opened == null
        ? const Left(ServerFailure('Ce colis n’a pas de référence logistique.'))
        : Right(opened!);
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

const _parcel = ColisParcel(
  uuid: '00000000-0000-4000-8000-000000000010',
  status: 'in_transit',
  weightGrams: 5200,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  reference: 'KC-20261206-00042',
  origin: 'Cotonou',
  destination: 'Parakou',
  senderName: 'Kossi AGBO',
  lineName: 'Ligne A1',
);

/// Une description qui passe le seuil des 40 signes exigés avant envoi.
const _description =
    'Le carton est arrivé écrasé sur un angle, le scellé est rompu.';

void main() {
  setUpAll(AppLocalization.preloadAll);

  tearDown(getIt.reset);

  Future<void> pump(
    WidgetTester tester,
    _Server server, {
    bool held = true,
  }) async {
    tester.view.physicalSize = const Size(390 * 3, 2600 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    getIt.registerFactory<ColisIncidentCubit>(() => ColisIncidentCubit(server));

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
        home: ColisIncidentPage(
          args: held
              ? ColisIncidentArgs(parcelUuid: _parcel.uuid, parcel: _parcel)
              : null,
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  /// Choisit un motif, écrit la description, puis envoie.
  Future<void> fill(WidgetTester tester, String reason) async {
    await tester.tap(find.text(reason));
    await tester.pumpAndSettle();

    await tester.enterText(find.byType(TextField), _description);
    await tester.pumpAndSettle();

    await tester.tap(find.text('Envoyer le signalement'));
    await tester.pumpAndSettle();
  }

  testWidgets('le colis rappelé est celui que l’appelant a passé', (
    tester,
  ) async {
    await pump(tester, _Server());

    // Et non un colis de démonstration : l'écran lisait auparavant la
    // simulation, quelle que soit la référence reçue.
    expect(find.text('KC-20261206-00042'), findsOneWidget);
    expect(find.textContaining('Cotonou'), findsOneWidget);
    expect(find.textContaining('Kossi AGBO'), findsOneWidget);
    // Rien n'est parti : pas de dossier à montrer.
    expect(find.text('DOSSIER ENREGISTRÉ'), findsNothing);
  });

  testWidgets('le motif choisi part dans le vocabulaire du serveur', (
    tester,
  ) async {
    final server = _Server();
    await pump(tester, server);

    await fill(tester, 'Écart de garde');

    // `custody` côté écran, `custody_discrepancy` côté API : le serveur
    // renvoie 422 sur toute autre valeur.
    expect(server.reports.single['kind'], 'custody_discrepancy');
    expect(server.reports.single['parcel'], _parcel.uuid);
    expect(server.reports.single['description'], _description);
    // La clé d'idempotence évite qu'un réessai ouvre un second dossier.
    expect(server.reports.single['key'], isNotNull);
  });

  testWidgets('le numéro affiché est celui que le serveur rend', (
    tester,
  ) async {
    await pump(tester, _Server());

    await fill(tester, 'Dommage');

    expect(find.text('DOSSIER ENREGISTRÉ'), findsOneWidget);
    expect(find.text('00000000-0000-4000-8000-000000000030'), findsOneWidget);
    // Le bouton se verrouille : un second envoi ouvrirait un doublon.
    expect(find.text('Signalement envoyé'), findsOneWidget);
  });

  testWidgets('un refus du serveur se dit, et ne montre aucun dossier', (
    tester,
  ) async {
    await pump(tester, _Server(opened: null));

    await fill(tester, 'Perte');

    expect(
      find.text('Ce colis n’a pas de référence logistique.'),
      findsOneWidget,
    );
    expect(find.text('DOSSIER ENREGISTRÉ'), findsNothing);
    // Le bouton reste offert : l'échec n'est pas définitif.
    expect(find.text('Envoyer le signalement'), findsOneWidget);

    // Le toast porte un minuteur : le laisser pendre ferait échouer le
    // test à la destruction de l'arbre.
    await tester.pump(const Duration(seconds: 4));
  });

  testWidgets('sans colis désigné, l’écran le dit plutôt qu’un formulaire', (
    tester,
  ) async {
    await pump(tester, _Server(), held: false);

    expect(find.text('Aucun envoi désigné'), findsOneWidget);
    expect(find.byType(TextField), findsNothing);
  });
}
