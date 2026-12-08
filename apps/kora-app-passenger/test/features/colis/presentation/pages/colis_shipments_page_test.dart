// « Mes envois & réceptions » — ce que l'écran dit de lui-même.
//
// La liste affichait « Aucun envoi actif dans cet onglet » dans les
// trois cas : pendant la lecture, après son échec, et quand le compte
// n'avait vraiment rien. L'accueil montrait quatorze envois au même
// moment ; le voyageur n'avait aucun moyen de savoir lequel des deux
// écrans disait vrai, ni qu'il pouvait réessayer. Ces tests tiennent
// la distinction.

import 'dart:async';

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
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_shipments_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_tracking_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_shipments_page.dart';

/// Un serveur dont on tient la réponse à la main.
///
/// Chaque appel à `GET parcels` ouvre un [Completer] : le test décide
/// quand — et comment — il se dénoue. C'est le seul moyen d'observer
/// l'écran *pendant* la lecture, là où se trouvait le défaut.
class _Server implements ColisRepository {
  final pending = <Completer<Either<Failure, List<ColisParcel>>>>[];

  @override
  Future<Either<Failure, List<ColisParcel>>> parcels() {
    final call = Completer<Either<Failure, List<ColisParcel>>>();
    pending.add(call);

    return call.future;
  }

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

void main() {
  setUpAll(AppLocalization.preloadAll);

  tearDown(getIt.reset);

  Future<_Server> pump(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1800 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    final server = _Server();
    getIt
      ..registerFactory<ColisShipmentsCubit>(() => ColisShipmentsCubit(server))
      ..registerFactory<ColisTrackingCubit>(() => ColisTrackingCubit(server));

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
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(disableAnimations: true),
          child: child!,
        ),
        home: const ColisShipmentsPage(),
      ),
    );
    await tester.pump();

    return server;
  }

  testWidgets('pendant la lecture, l\'écran attend au lieu de se dire vide', (
    tester,
  ) async {
    final server = await pump(tester);

    // La requête est en vol : rien n'autorise encore à conclure que le
    // compte n'a pas d'envoi.
    expect(server.pending, hasLength(1));
    expect(find.text('Lecture de vos envois…'), findsOneWidget);
    expect(find.text('Aucun envoi actif dans cet onglet'), findsNothing);

    server.pending.single.complete(const Right([]));
    await tester.pumpAndSettle();
  });

  testWidgets('la lecture refusée se lit, et se rejoue', (tester) async {
    final server = await pump(tester);

    server.pending.single.complete(
      const Left(ServerFailure('Service momentanément indisponible.')),
    );
    await tester.pumpAndSettle();

    // Le motif vient du serveur, pas d'un texte générique : c'est lui
    // qui sait si c'est la connexion ou le service.
    expect(find.text('Envois indisponibles'), findsOneWidget);
    expect(find.text('Service momentanément indisponible.'), findsOneWidget);
    expect(find.text('Aucun envoi actif dans cet onglet'), findsNothing);

    await tester.tap(find.text('Réessayer'));
    await tester.pump();

    // Un échec n'est pas un état définitif : l'écran rappelle le
    // serveur sans qu'il faille ressortir de l'onglet.
    expect(server.pending, hasLength(2));

    server.pending.last.complete(const Right([]));
    await tester.pumpAndSettle();
  });

  testWidgets('le compte sans envoi garde son étagère vide', (tester) async {
    final server = await pump(tester);

    server.pending.single.complete(const Right([]));
    await tester.pumpAndSettle();

    // Là, et seulement là, le vide est une information vraie.
    expect(find.text('Aucun envoi actif dans cet onglet'), findsOneWidget);
    expect(find.text('Lecture de vos envois…'), findsNothing);
    expect(find.text('Envois indisponibles'), findsNothing);
  });
}
