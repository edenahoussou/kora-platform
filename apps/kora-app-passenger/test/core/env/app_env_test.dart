// Ce que l'environnement décide d'ouvrir.
//
// `AppEnv.current` ne se pose qu'une fois par processus : une règle qui
// dépend de l'environnement ne peut donc pas se vérifier en montant
// l'application deux fois. Elle se lit ici, sur les trois
// configurations, sans rien afficher.

import 'package:flutter_test/flutter_test.dart';
import 'package:kora_app_passenger/core/env/app_env.dart';

void main() {
  group('le module Colis', () {
    test('reste fermé en production', () {
      // Le réseau Colis n'ouvre aucune liaison : promettre l'écran à un
      // voyageur le mènerait à deux sélecteurs vides.
      expect(AppEnv.prod.opensColis, isFalse);
    });

    test('s’ouvre en recette et en développement', () {
      // C'est là qu'on regarde l'écran réel, avec les vraies réponses du
      // serveur plutôt qu'une simulation.
      expect(AppEnv.staging.opensColis, isTrue);
      expect(AppEnv.dev.opensColis, isTrue);
    });
  });
}
