import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart'
    show KoraButton;
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/app/theme/app_theme.dart';
import 'package:kora_ops_mobile/core/widgets/traveller_form.dart';
import 'package:kora_ops_mobile/features/vente_guichet/data/models/guichet_sale_dtos.dart';
import 'package:kora_ops_mobile/features/vente_guichet/domain/entities/guichet_payment.dart';

void main() {
  group('Remise groupe', () {
    test('la réservation rend sous-total et remise groupe', () {
      final GuichetBooking? booking = GuichetSaleDtos.booking(<String, dynamic>{
        'data': <String, dynamic>{
          'uuid': '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e',
          'total_amount': 45000,
          'subtotal_amount': 50000,
          'promotion_discount_amount': 0,
          'currency': 'XOF',
        },
      });

      expect(booking, isNotNull);
      expect(booking!.subtotalAmount, 50000);
      expect(booking.groupDiscountAmount, 5000);
    });

    test('sans remise, le sous-total vaut le total', () {
      final GuichetBooking? booking = GuichetSaleDtos.booking(<String, dynamic>{
        'data': <String, dynamic>{
          'uuid': '9b1deb4d-3b7d-4bad-9bdd-2b0d7b3dcb6e',
          'total_amount': 5000,
          'currency': 'XOF',
        },
      });

      expect(booking!.subtotalAmount, 5000);
      expect(booking.groupDiscountAmount, 0);
    });
  });

  testWidgets('chaque voyageur certifie sa propre saisie', (
    WidgetTester tester,
  ) async {
    List<TravellerEntry>? submitted;
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        home: Scaffold(
          body: TravellerForm(
            seatLabels: const <String>['1A', '1B'],
            international: false,
            onBack: () {},
            onSubmit: (List<TravellerEntry> t) => submitted = t,
          ),
        ),
      ),
    );

    const String certify =
        'Je certifie l’exactitude des informations saisies pour ce passager.';

    // Comme au guichet web : un voyageur à la fois, avec ses onglets.
    expect(find.text('Renseigner chaque voyageur'), findsOneWidget);
    expect(find.text('0/2 complété'), findsOneWidget);
    expect(find.text('Voyageur 1 · 1A'), findsOneWidget);
    expect(find.text('Voyageur 2 · 1B'), findsOneWidget);
    expect(find.text('1 / 2'), findsOneWidget);
    expect(find.text(certify), findsOneWidget);

    await tester.tap(find.text('Voyageur 2 · 1B'));
    await tester.pump();
    expect(find.text('2 / 2'), findsOneWidget);
    expect(find.text(certify), findsOneWidget);

    // Tant que les voyageurs ne sont pas complets, « Enregistrer » reste
    // désactivé : un appui ne fait rien.
    KoraButton submit() => tester.widget<KoraButton>(
      find.ancestor(
        of: find.text('Enregistrer et continuer'),
        matching: find.byType(KoraButton),
      ),
    );
    expect(submit().onPressed, isNull);
    await tester.tap(find.text('Enregistrer et continuer'));
    await tester.pump();
    expect(find.text('2 / 2'), findsOneWidget);
    expect(submitted, isNull);
  });

  testWidgets('« Enregistrer » s’active une fois le voyageur complet', (
    WidgetTester tester,
  ) async {
    List<TravellerEntry>? submitted;
    await tester.pumpWidget(
      MaterialApp(
        theme: AppTheme.light,
        home: Scaffold(
          body: TravellerForm(
            seatLabels: const <String>['1A'],
            international: false,
            onBack: () {},
            onSubmit: (List<TravellerEntry> t) => submitted = t,
          ),
        ),
      ),
    );
    KoraButton submit() => tester.widget<KoraButton>(
      find.ancestor(
        of: find.text('Enregistrer et continuer'),
        matching: find.byType(KoraButton),
      ),
    );
    expect(submit().onPressed, isNull);

    final Finder fields = find.byType(TextField);
    await tester.enterText(fields.at(0), 'Kévine');
    await tester.enterText(fields.at(1), 'Nassara');
    await tester.enterText(fields.at(2), '0197000001');
    await tester.pump();
    // Champs remplis mais exactitude pas encore certifiée.
    expect(submit().onPressed, isNull);

    await tester.tap(
      find.text(
        'Je certifie l’exactitude des informations saisies pour ce passager.',
      ),
    );
    await tester.pump();
    expect(submit().onPressed, isNotNull);

    await tester.tap(find.text('Enregistrer et continuer'));
    await tester.pump();
    expect(submitted, hasLength(1));
  });
}
