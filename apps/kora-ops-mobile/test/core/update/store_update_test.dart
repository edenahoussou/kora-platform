// La mise à jour via les boutiques : remise à Google Play là où il
// existe, décidée par l'app là où la boutique ne sait pas la faire.
//
// Sur Android il ne reste qu'un arbitrage à tester — imposer ou proposer
// —, et il se lit dans la priorité choisie au moment de publier. Sur iOS
// c'est l'app qui compare, et le cas qui compte le plus est celui de
// l'agent **à jour** : il ne doit rien se voir proposer, à aucun
// lancement.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_ops_mobile/core/update/app_version.dart';
import 'package:kora_ops_mobile/core/update/installed_version.dart';
import 'package:kora_ops_mobile/core/update/release_catalog.dart';
import 'package:kora_ops_mobile/core/update/store_update.dart';
import 'package:kora_ops_mobile/core/update/update_gateway.dart';

class FakeGateway implements UpdateGateway {
  FakeGateway({this.supported = true, this.update});

  bool supported;
  PlayUpdate? update;

  var immediates = 0;
  var flexibles = 0;
  var asked = 0;

  @override
  bool get isSupported => supported;

  @override
  Future<PlayUpdate?> pending() async {
    asked++;
    return supported ? update : null;
  }

  @override
  Future<void> startImmediate() async => immediates++;

  @override
  Future<void> startFlexible() async => flexibles++;
}

/// Play ne propose rien : on n'observe alors que le chemin boutique.
class QuietGateway implements UpdateGateway {
  const QuietGateway();

  @override
  bool get isSupported => false;

  @override
  Future<PlayUpdate?> pending() async => null;

  @override
  Future<void> startImmediate() async {}

  @override
  Future<void> startFlexible() async {}
}

class FixedInstalled implements InstalledVersion {
  const FixedInstalled(this.raw);

  final String? raw;

  @override
  Future<AppVersion?> current() async => AppVersion.tryParse(raw);
}

class FixedCatalog implements ReleaseCatalog {
  const FixedCatalog(this.raw);

  final String? raw;

  @override
  Future<StoreRelease?> latest(AppVersion installed) async {
    final version = AppVersion.tryParse(raw);
    if (version == null) return null;

    return StoreRelease(
      version: version,
      storeUrl: 'https://apps.apple.com/bj/app/kora-ops-mobile/id000000000',
    );
  }
}

PlayUpdate update({
  int priority = 0,
  bool immediate = true,
  bool flexible = true,
}) => PlayUpdate(
  immediateAllowed: immediate,
  flexibleAllowed: flexible,
  priority: priority,
);

void main() {
  late FakeGateway gateway;

  setUp(() => gateway = FakeGateway());

  group('Google Play', () {
    /// Le chemin Android : le catalogue de boutique y est muet, parce que
    /// Play fait déjà le travail.
    StoreUpdate play() => StoreUpdate(
      gateway,
      const SilentReleaseCatalog(),
      const FixedInstalled('1.0.3'),
    );

    test('sans mise à jour en attente, il ne se passe rien', () async {
      await play().run();

      expect(gateway.immediates, 0);
      expect(gateway.flexibles, 0);
    });

    test('une priorité basse se propose sans interrompre', () async {
      gateway.update = update(priority: 2);

      await play().run();

      // « Flexible » : le téléchargement se fait en tâche de fond, l'agent
      // continue à travailler pendant ce temps.
      expect(gateway.flexibles, 1);
      expect(gateway.immediates, 0);
    });

    test('une priorité haute s’impose', () async {
      gateway.update = update(priority: 4);

      await play().run();

      expect(gateway.immediates, 1);
      expect(gateway.flexibles, 0);
    });

    test('une priorité haute que Play refuse d’imposer se propose', () async {
      // Play peut interdire le mode immédiat selon l'écart de versions.
      // Mieux vaut alors proposer que ne rien faire.
      gateway.update = update(priority: 5, immediate: false);

      await play().run();

      expect(gateway.immediates, 0);
      expect(gateway.flexibles, 1);
    });

    test('si Play n’autorise aucun mode, on n’insiste pas', () async {
      gateway.update = update(priority: 5, immediate: false, flexible: false);

      await play().run();

      expect(gateway.immediates, 0);
      expect(gateway.flexibles, 0);
    });

    test('hors Android store, rien n’est tenté', () async {
      gateway.supported = false;
      gateway.update = update(priority: 5);

      await play().run();

      expect(gateway.immediates, 0);
      expect(gateway.flexibles, 0);
    });

    test('là où Play décide, l’app ne propose rien par-dessus', () async {
      // Deux propositions pour une seule mise à jour, c'en est une de
      // trop : le catalogue reste muet partout où la boutique agit.
      gateway.update = update(priority: 4);

      expect(await play().storeUpdate(), isNull);
    });
  });

  group('boutique', () {
    /// L'app installée en [installed], la boutique en [store].
    Future<StoreRelease?> decide({
      required String? installed,
      required String? store,
    }) => StoreUpdate(
      const QuietGateway(),
      FixedCatalog(store),
      FixedInstalled(installed),
    ).storeUpdate();

    test('une version plus récente en boutique se propose', () async {
      final release = await decide(installed: '1.0.0+5', store: '1.0.3');

      expect(release?.version.toString(), '1.0.3');
      expect(release?.storeUrl, contains('apps.apple.com'));
    });

    test('une app à jour ne se voit rien proposer', () async {
      // Le piège : si la numérotation du bundle et celle de la boutique
      // divergent, tout le monde se voit réclamer une mise à jour à chaque
      // lancement — y compris les gens à jour.
      expect(await decide(installed: '1.0.3', store: '1.0.3'), isNull);
      expect(await decide(installed: '1.0.3+6', store: '1.0.3'), isNull);
    });

    test('une app en avance sur la boutique se tait', () async {
      // Un build de test, ou une version validée mais pas encore visible :
      // rien à proposer.
      expect(await decide(installed: '1.1.0', store: '1.0.3'), isNull);
    });

    test('le dixième correctif se propose bien après le neuvième', () async {
      final release = await decide(installed: '1.0.9', store: '1.0.10');

      expect(release?.version.toString(), '1.0.10');
    });

    test('une boutique muette ne fait rien proposer', () async {
      // Application absente de la fiche, réseau coupé, réponse illisible.
      expect(await decide(installed: '1.0.0', store: null), isNull);
    });

    test('une version installée illisible ne fait rien proposer', () async {
      // Sans la moitié gauche de la comparaison, il n'y a pas de
      // comparaison — et surtout pas de mise à jour à réclamer.
      expect(await decide(installed: null, store: '1.0.3'), isNull);
    });
  });
}
