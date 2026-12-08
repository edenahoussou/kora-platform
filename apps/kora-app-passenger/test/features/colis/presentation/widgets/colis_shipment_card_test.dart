// La carte d'un envoi sur l'accueil Colis.
//
// Elle reprend la maquette `colis_accueil_kora` : fond blanc, pastille
// d'état, référence, corridor, frise en trois temps, dernière mise à
// jour et arrivée estimée. Ce qui n'a pas de source dans
// `GET parcels` ne s'affiche pas — c'est ce que ces tests tiennent.

import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/l10n/app_localization.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_parcel.dart';
import 'package:kora_app_passenger/features/colis/domain/entities/colis_tracking.dart';
import 'package:kora_app_passenger/features/colis/presentation/widgets/colis_shipment_card.dart';

ColisParcel _parcel({
  String status = 'in_transit',
  String? reference = 'KC-20261207-11067',
  String? lineName,
  DateTime? eta,
  DateTime? trackingUpdatedAt,
  List<ColisTrackingEvent> timeline = const [],
}) => ColisParcel(
  uuid: 'p1',
  status: status,
  weightGrams: 5400,
  declaredGrams: 5000,
  inspectionState: 'accepted',
  reference: reference,
  origin: 'Cotonou',
  destination: 'Parakou',
  lineName: lineName,
  eta: eta,
  trackingUpdatedAt: trackingUpdatedAt,
  timeline: timeline,
);

void main() {
  setUpAll(AppLocalization.preloadAll);

  Future<void> pump(
    WidgetTester tester,
    ColisParcel parcel, {
    bool dark = false,
  }) async {
    await tester.pumpWidget(
      MaterialApp(
        theme: dark ? AppTheme.dark : AppTheme.light,
        locale: const Locale('fr', 'FR'),
        supportedLocales: const [Locale('fr', 'FR')],
        localizationsDelegates: const [
          AppLocalization.delegate,
          GlobalMaterialLocalizations.delegate,
          GlobalWidgetsLocalizations.delegate,
          GlobalCupertinoLocalizations.delegate,
        ],
        // Le point qui bat devant l'état d'un envoi tourne sans fin :
        // sans ce drapeau, `pumpAndSettle` attendrait qu'il s'arrête.
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context).copyWith(disableAnimations: true),
          child: child!,
        ),
        home: Scaffold(
          body: SingleChildScrollView(
            child: ColisShipmentCard(parcel: parcel, onDetails: () {}),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('un colis en route montre la frise et son état', (tester) async {
    await pump(tester, _parcel(lineName: 'Ligne A1'));

    expect(find.text('EN TRANSIT'), findsOneWidget);
    expect(find.text('KC-20261207-11067'), findsOneWidget);
    // Deux fois : le corridor en tête, et la ville de dépôt sous la
    // première étape de la frise — le serveur ne nomme pas le hub ici,
    // la carte retombe donc sur la ville d'origine.
    expect(find.textContaining('Cotonou'), findsNWidgets(2));
    // La frise : déposé au hub, en route, hub d'arrivée.
    expect(find.text('Déposé au hub'), findsOneWidget);
    expect(find.text('En route'), findsOneWidget);
    expect(find.text('Hub Parakou'), findsOneWidget);
    // La ligne du départ affecté remplace le poids sous le corridor.
    expect(find.textContaining('Ligne A1'), findsWidgets);
  });

  testWidgets('sans arrivée estimée, la case le dit par un tiret', (
    tester,
  ) async {
    // `GET parcels` ne publie `eta` et `tracking_updated_at` qu'une
    // fois le départ affecté et la position relevée. La case reste :
    // la faire disparaître donnait une carte différente d'un colis à
    // l'autre, sans qu'on sache laquelle manquait.
    await pump(tester, _parcel());

    expect(find.text('Arrivée estimée'), findsOneWidget);
    expect(find.text('Dernière mise à jour'), findsOneWidget);
    expect(find.text('—'), findsNWidgets(2));
  });

  testWidgets('les jalons donnent l’heure de chaque étape', (tester) async {
    // Les heures ne viennent que du détail d'un colis : la liste du
    // serveur ne charge pas `events`.
    final day = DateTime.now();
    await pump(
      tester,
      _parcel(
        status: 'in_transit',
        timeline: [
          ColisTrackingEvent(
            kind: 'weighed',
            observedAt: DateTime(day.year, day.month, day.day, 13, 40),
          ),
          ColisTrackingEvent(
            kind: 'in_transit',
            observedAt: DateTime(day.year, day.month, day.day, 14, 15),
          ),
        ],
      ),
    );

    expect(find.text('13:40'), findsOneWidget);
    expect(find.text('Bus · 14:15'), findsOneWidget);
    // Le dernier jalon tient lieu de pointage tant que le car n'est
    // pas suivi.
    expect(find.textContaining('14:15'), findsNWidgets(2));
  });

  testWidgets('l’arrivée estimée s’affiche quand le serveur la donne', (
    tester,
  ) async {
    final now = DateTime.now();
    await pump(
      tester,
      _parcel(
        eta: DateTime(now.year, now.month, now.day, 16, 30),
        trackingUpdatedAt: DateTime(now.year, now.month, now.day, 14, 15),
      ),
    );

    expect(find.text('Arrivée estimée'), findsOneWidget);
    expect(find.text('Dernière mise à jour'), findsOneWidget);
    expect(find.textContaining('16:30'), findsWidgets);
    expect(find.textContaining('14:15'), findsOneWidget);
  });

  testWidgets('un dossier sans référence le dit', (tester) async {
    // La référence naît au paiement : avant, il n'y a rien à copier.
    await pump(tester, _parcel(status: 'preregistered', reference: null));

    expect(find.text('Référence après paiement'), findsOneWidget);
    expect(find.byIcon(Icons.copy_rounded), findsNothing);
    // Rien n'est déposé : pas de frise à montrer.
    expect(find.text('Déposé au hub'), findsNothing);
  });

  testWidgets('l’étape franchie passe au doré, celle en cours au marine', (
    tester,
  ) async {
    // Les couleurs de la marque, et non le bleu digital : le doré dit
    // ce qui est derrière, le marine ce qui court.
    await pump(tester, _parcel(status: 'arrived'));

    Iterable<Color?> circles() => tester
        .widgetList<Container>(find.byType(Container))
        .map((container) => container.decoration)
        .whereType<BoxDecoration>()
        .where((decoration) => decoration.shape == BoxShape.circle)
        .map((decoration) => decoration.color);

    // Deux étapes derrière — déposé, en route — et l'arrivée en cours.
    expect(find.byIcon(Icons.check_rounded), findsNWidgets(2));
    expect(circles().where((color) => color == AppColors.gold), hasLength(2));
    expect(circles(), contains(AppColors.kora));
    expect(circles(), isNot(contains(AppColors.digital)));
  });

  testWidgets('en thème sombre, le marine cède la place au clair', (
    tester,
  ) async {
    // Le marine de la marque se perd sur le fond navy : le car du
    // corridor y était un fantôme, et la pastille de l'étape en cours
    // avec lui.
    await pump(tester, _parcel(status: 'arrived'), dark: true);

    final bus = tester.widget<Icon>(find.byIcon(Icons.directions_bus_rounded));
    expect(bus.color, isNot(AppColors.kora));

    // Le doré, lui, tient sur les deux fonds : les étapes franchies
    // ne bougent pas.
    final circles = tester
        .widgetList<Container>(find.byType(Container))
        .map((container) => container.decoration)
        .whereType<BoxDecoration>()
        .where((decoration) => decoration.shape == BoxShape.circle)
        .map((decoration) => decoration.color);
    expect(circles.where((color) => color == AppColors.gold), hasLength(2));
  });

  testWidgets('un dossier clos n’affiche plus de trajet', (tester) async {
    // Retiré : il n'y a plus d'étape devant lui, et le point qui bat
    // ferait attendre une suite qui ne vient pas.
    await pump(tester, _parcel(status: 'withdrawn'));

    expect(find.text('Déposé au hub'), findsNothing);
    // L'essentiel reste : l'état, la référence et l'accès au détail.
    expect(find.text('RETIRÉ'), findsOneWidget);
    expect(find.text('Détails de l’acheminement'), findsOneWidget);
  });
}
