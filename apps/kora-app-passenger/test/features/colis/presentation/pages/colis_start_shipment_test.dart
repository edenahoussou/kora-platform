// Ouvrir un envoi, d'où qu'on parte.
//
// Les deux boutons « Nouvel envoi » de « Mes envois & réceptions »
// poussaient vers l'itinéraire sans ouvrir de brouillon. L'expéditeur
// restait vide, et comme l'étape des coordonnées exige un nom de
// déposant — il vient du compte, il ne se saisit pas —, « Continuer
// vers le récapitulatif » restait mort sans que rien l'explique. Ce
// test tient la règle : le brouillon naît avec le compte connecté.

import 'package:dartz/dartz.dart';
import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:kora_app_passenger/core/di/injector.dart';
import 'package:kora_app_passenger/core/error/failures.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/core/router/app_router.dart';
import 'package:kora_app_passenger/features/auth/presentation/bloc/auth_bloc.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/repositories/colis_repository.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_draft_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_shipments_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/bloc/colis_tracking_cubit.dart';
import 'package:kora_app_passenger/features/colis/presentation/pages/colis_shipments_page.dart';

import '../../../../support/stub_auth_repository.dart';

/// Un serveur qui ne rend aucun envoi : la liste s'ouvre sur son vide,
/// et c'est là que se trouve le second bouton de création.
class _Server implements ColisRepository {
  @override
  Future<Either<Failure, List<ColisParcel>>> parcels() async => const Right([]);

  @override
  dynamic noSuchMethod(Invocation invocation) =>
      Future<Either<Failure, Never>>.value(
        const Left(ServerFailure('appel inattendu')),
      );
}

void main() {
  setUpAll(AppLocalization.preloadAll);

  tearDown(getIt.reset);

  Future<void> pump(WidgetTester tester) async {
    tester.view.physicalSize = const Size(390 * 3, 1800 * 3);
    tester.view.devicePixelRatio = 3;
    addTearDown(tester.view.reset);

    final server = _Server();
    getIt
      ..registerLazySingleton<ColisDraftCubit>(ColisDraftCubit.new)
      ..registerFactory<ColisShipmentsCubit>(() => ColisShipmentsCubit(server))
      ..registerFactory<ColisTrackingCubit>(() => ColisTrackingCubit(server));

    final router = GoRouter(
      initialLocation: AppRouter.colisShipmentsPath,
      routes: [
        GoRoute(
          path: AppRouter.colisShipmentsPath,
          builder: (context, state) => const ColisShipmentsPage(),
        ),
        GoRoute(
          path: AppRouter.colisRoutePath,
          builder: (context, state) =>
              const Scaffold(body: Text('étape itinéraire')),
        ),
      ],
    );
    addTearDown(router.dispose);

    final auth = AuthBloc(StubAuthRepository())
      ..add(AuthSessionOpened(StubAuthRepository.session));
    addTearDown(auth.close);

    await tester.pumpWidget(
      BlocProvider<AuthBloc>.value(
        value: auth,
        child: MaterialApp.router(
          theme: AppTheme.light,
          locale: const Locale('fr', 'FR'),
          supportedLocales: const [Locale('fr', 'FR')],
          localizationsDelegates: const [
            AppLocalization.delegate,
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          routerConfig: router,
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('« Nouvel envoi » ouvre le brouillon avec le compte connecté', (
    tester,
  ) async {
    await pump(tester);

    final create = find.text('Nouvel envoi');
    // Deux portes vers le même geste : celle de l'en-tête et celle de
    // l'étagère vide. Toutes deux doivent ouvrir un brouillon.
    expect(create, findsWidgets);

    await tester.tap(create.first);
    await tester.pumpAndSettle();

    // C'est le manque que signalait la recette : on arrivait bien à
    // l'étape, mais sans déposant, et le parcours mourait deux écrans
    // plus loin sur un bouton inerte.
    expect(find.text('étape itinéraire'), findsOneWidget);
    expect(getIt<ColisDraftCubit>().state.senderName, 'Aïcha HOUNKPÈ');
  });
}
