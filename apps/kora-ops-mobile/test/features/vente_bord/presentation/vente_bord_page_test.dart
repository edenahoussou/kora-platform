import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/app/theme/app_theme.dart';
import 'package:kora_ops_mobile/features/ops/domain/entities/depart.dart';
import 'package:kora_ops_mobile/features/vente_bord/data/repositories/onboard_sale_demo_repository.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_fare.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_sale.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_seat.dart';
import 'package:kora_ops_mobile/features/vente_bord/domain/entities/onboard_segment.dart';
import 'package:kora_ops_mobile/features/vente_bord/presentation/cubit/onboard_sale_cubit.dart';
import 'package:kora_ops_mobile/features/vente_bord/presentation/pages/vente_bord_page.dart';

import '../../vente_guichet/presentation/vente_guichet_page_test.dart'
    show settle;

/// Chaque étape de la vente à bord s'affiche, et se quitte, sans écran
/// d'erreur.
void main() {
  late OnboardSaleCubit cubit;

  const Depart depart = Depart(
    id: 'dep-demo',
    route: 'Cotonou → Parakou',
    date: '2026-12-10',
    heure: '07:00',
    vehiculeImmat: 'AB 1234 RB',
    totalPlaces: 56,
    placesOccupees: 20,
  );

  Future<void> openSale(WidgetTester tester) async {
    await tester.binding.setSurfaceSize(const Size(400, 860));
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        home: Builder(
          builder: (BuildContext context) => Scaffold(
            body: Center(
              child: TextButton(
                onPressed: () => Navigator.of(context).push(
                  MaterialPageRoute<void>(
                    builder: (_) => BlocProvider<OnboardSaleCubit>(
                      create: (_) => cubit = OnboardSaleCubit(
                        OnboardSaleDemoRepository(),
                        departureUuid: depart.id,
                      ),
                      child: const VenteBordPage(depart: depart),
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

  Future<void> toStep(WidgetTester tester, OnboardSaleStep target) async {
    if (target == OnboardSaleStep.segment) return;
    final OnboardStop origin = cubit.state.window.boardableStops.first;
    cubit
      ..chooseOrigin(origin)
      ..chooseDestination(cubit.state.window.stops.last);
    await settle(tester);
    unawaited(cubit.loadSeats());
    await settle(tester);
    if (target == OnboardSaleStep.seat) return;
    cubit
      ..toggleSeat(
        cubit.state.seats.firstWhere((OnboardSeat s) => s.available).code,
      )
      ..goToTraveller();
    await settle(tester);
    if (target == OnboardSaleStep.traveller) return;
    unawaited(
      cubit.submitTravellers(const <OnboardTraveller>[
        OnboardTraveller(fullName: 'Awa Diallo', phone: '+2290190000000'),
      ]),
    );
    await settle(tester);
    if (target == OnboardSaleStep.fare) return;
    unawaited(cubit.holdSeat());
    await settle(tester);
  }

  for (final OnboardSaleStep step in <OnboardSaleStep>[
    OnboardSaleStep.segment,
    OnboardSaleStep.seat,
    OnboardSaleStep.traveller,
    OnboardSaleStep.fare,
    OnboardSaleStep.settlement,
  ]) {
    testWidgets('quitter à l’étape ${step.name} ne casse rien', (
      WidgetTester tester,
    ) async {
      await openSale(tester);
      await toStep(tester, step);
      expect(cubit.state.step, step);
      expect(tester.takeException(), isNull);
      final NavigatorState navigator = tester.state(find.byType(Navigator));
      navigator.pop();
      await settle(tester);
      expect(find.text('Vendre'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('billet émis puis « Vendre un autre » : repart sans erreur', (
    WidgetTester tester,
  ) async {
    await openSale(tester);
    await toStep(tester, OnboardSaleStep.settlement);
    unawaited(
      cubit.settle(
        option: cubit.state.paymentOptions.firstWhere(
          (OnboardPaymentOption o) => o.code == 'cash',
        ),
        amountReceived: cubit.state.fare?.amount,
      ),
    );
    for (int i = 0; i < 10 && !cubit.state.isSaleComplete; i++) {
      await settle(tester);
    }
    expect(cubit.state.isSaleComplete, isTrue);
    expect(tester.takeException(), isNull);

    await tester.tap(find.text('Vendre un autre'));
    await settle(tester);
    expect(tester.takeException(), isNull);
    expect(cubit.state.step, OnboardSaleStep.segment);
  });
}
