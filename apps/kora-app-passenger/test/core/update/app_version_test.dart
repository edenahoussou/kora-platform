// La comparaison de versions, segment par segment.
//
// Comparée comme du texte, `1.0.10` passerait avant `1.0.9` : l'app
// cesserait d'annoncer les mises à jour à partir du dixième correctif,
// sans que rien ne le signale.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/update/app_version.dart';

void main() {
  AppVersion parse(String raw) {
    final version = AppVersion.tryParse(raw);
    if (version == null) fail('« $raw » aurait dû se lire');
    return version;
  }

  group('lecture', () {
    test('lit la forme du pubspec', () {
      final version = parse('1.2.0+20');

      expect(version.segments, [1, 2, 0]);
      expect(version.build, 20);
      expect(version.toString(), '1.2.0+20');
    });

    test('un numéro de build absent vaut zéro', () {
      expect(parse('1.2.0').build, 0);
      expect(parse('1.2.0').toString(), '1.2.0');
    });

    test('le « v » des pages de release ne gêne pas', () {
      expect(parse('v1.2.0').segments, [1, 2, 0]);
    });

    test('deux segments suffisent', () {
      expect(parse('1.2').segments, [1, 2]);
    });

    test('ce qui ne se lit pas ne se compare pas', () {
      // Un champ mal rempli ne doit réclamer de mise à jour à personne.
      for (final raw in ['', '   ', 'bientôt', '1.x.0', '1.-2.0', '1.0.0+x']) {
        expect(AppVersion.tryParse(raw), isNull, reason: raw);
      }
      expect(AppVersion.tryParse(null), isNull);
    });
  });

  group('comparaison', () {
    test('le dixième correctif passe bien après le neuvième', () {
      // Le piège que la comparaison de texte ne voit pas.
      expect(parse('1.0.10').isNewerThan(parse('1.0.9')), isTrue);
      expect(parse('1.0.9').isNewerThan(parse('1.0.10')), isFalse);
    });

    test('la boutique devant l’installée', () {
      expect(parse('1.2.0').isNewerThan(parse('1.0.0')), isTrue);
      expect(parse('2.0.0').isNewerThan(parse('1.9.9')), isTrue);
    });

    test('à version égale, le build départage', () {
      // Une correction publiée sans changer `1.2.0` n'augmente que le
      // build, et c'est pourtant une version plus récente.
      expect(parse('1.2.0+21').isNewerThan(parse('1.2.0+20')), isTrue);
      expect(parse('1.2.0+20').isNewerThan(parse('1.2.0+20')), isFalse);
    });

    test('un segment manquant vaut zéro', () {
      expect(parse('1.2').isNewerThan(parse('1.2.0')), isFalse);
      expect(parse('1.2.1').isNewerThan(parse('1.2')), isTrue);
    });

    test('la même version n’est jamais en retard', () {
      // Le cas qui compte le plus : un voyageur parfaitement à jour ne
      // doit rien se voir proposer, à aucun lancement.
      expect(parse('1.2.0+20').isNewerThan(parse('1.2.0+20')), isFalse);
      expect(parse('1.2.0').isNewerThan(parse('1.2.0')), isFalse);
    });
  });
}
