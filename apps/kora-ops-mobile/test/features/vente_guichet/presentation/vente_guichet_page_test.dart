import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/app/theme/app_theme.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_seat.dart';
import 'package:kora_ops_mobile/features/vente_guichet/data/repositories/guichet_sale_demo_repository.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_catalog.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_traveller.dart';
import 'package:kora_ops_mobile/features/vente_guichet/presentation/cubit/guichet_sale_cubit.dart';
import 'package:kora_ops_mobile/features/vente_guichet/presentation/pages/vente_guichet_page.dart';

/// Chaque étape de la vente guichet s'affiche, et se quitte, sans écran
/// d'erreur.
void main() {
  late GuichetSaleCubit cubit;

  Future<void> openSale(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(400, 860));
    final GuichetSaleDemoRepository repository = GuichetSaleDemoRepository();
    final List<GuichetCity> cities = (await tester.runAsync(repository.cities))!
        .when(
          onSuccess: (List<GuichetCity> c) => c,
          onFailure: (_) => <GuichetCity>[],
        );

    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        home: Builder(
          builder: (BuildContext context) => Scaffold(
            body: Center(
              child: TextButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => BlocProvider<GuichetSaleCubit>(
                      create: (_) => cubit = GuichetSaleCubit(
                        repository,
                        criteria: GuichetSearchCriteria(
                          origin: cities[0],
                          destination: cities[1],
                          date: DateTime.now().add(const Duration(days: 1)),
                        ),
                        pollInterval: const Duration(milliseconds: 100),
                      ),
                      child: const VenteGuichetPage(),
                    ),
                  ),
                ),
                child: const Text('Vendre'),
              ),
            ),
          ),
        ),
      ),
    );
    await tester.tap(find.text('Vendre'));
    await settle(tester);
  }

  Future<void> leave(WidgetTester tester) async {
    final NavigatorState navigator = tester.state(find.byType(Navigator));
    navigator.pop();
    await settle(tester);
    expect(find.text('Vendre'), findsOneWidget);
  }

  Future<void> toStep(WidgetTester tester, GuichetSaleStep target) async {
    if (target == GuichetSaleStep.departures) return;
    unawaited(
      cubit.chooseDeparture(
        cubit.state.departures.firstWhere((GuichetDeparture d) => !d.isSoldOut),
      ),
    );
    await settle(tester);
    if (target == GuichetSaleStep.seat) return;
    cubit
      ..toggleSeat(
        cubit.state.seats.firstWhere((OnboardSeat s) => s.available).code,
      )
      ..toTraveller();
    await settle(tester);
    if (target == GuichetSaleStep.traveller) return;
    unawaited(
      cubit.submitTravellers(<GuichetTraveller>[
        GuichetTraveller(
          firstName: 'Awa',
          lastName: 'Diallo',
          phone: '+2290190000000',
          seatCode: cubit.state.selectedSeatCodes.first,
        ),
      ]),
    );
    await settle(tester);
    if (target == GuichetSaleStep.settlement) return;
    unawaited(
      cubit.pay(option: cubit.state.paymentOptions.first, phone: '0190000000'),
    );
    await settle(tester);
  }

  for (final GuichetSaleStep step in <GuichetSaleStep>[
    GuichetSaleStep.departures,
    GuichetSaleStep.seat,
    GuichetSaleStep.traveller,
    GuichetSaleStep.settlement,
  ]) {
    testWidgets('quitter à l’étape ${step.name} ne casse rien', (
      WidgetTester tester,
    ) async {
      await openSale(tester);
      await toStep(tester, step);
      expect(cubit.state.step, step);
      expect(tester.takeException(), isNull);
      await leave(tester);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('une vente payée va jusqu’au billet, puis se quitte', (
    WidgetTester tester,
  ) async {
    await openSale(tester);
    await toStep(tester, GuichetSaleStep.issued);
    await settle(tester);
    await settle(tester);
    expect(cubit.state.step, GuichetSaleStep.issued);
    expect(cubit.state.outcome?.tickets, isNotEmpty);
    expect(find.text('Paiement confirmé'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await leave(tester);
  });

  testWidgets('retour Android depuis le paiement : voyageurs pré-remplis', (
    WidgetTester tester,
  ) async {
    await openSale(tester);
    await toStep(tester, GuichetSaleStep.settlement);
    expect(cubit.state.step, GuichetSaleStep.settlement);

    await tester.binding.handlePopRoute();
    await settle(tester);

    expect(cubit.state.step, GuichetSaleStep.traveller);
    expect(cubit.state.busy, GuichetSaleBusy.none);
    expect(find.text('Awa'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}

/// Laisse passer les délais du dépôt démo (450 ms) et les animations.
Future<void> settle(WidgetTester tester) async {
  for (int i = 0; i < 12; i++) {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 120)),
    );
    await tester.pump(const Duration(milliseconds: 100));
  }
}
