import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../pages/mobile_money_page.dart';

/// La vignette d'un opérateur.
///
/// Les logos fournis par KORA vivent dans `assets/images/operators`, un
/// fichier par **code réseau** : la vignette se trouve alors sans table
/// de correspondance. Un réseau annoncé par le serveur sans logo au
/// dépôt garde sa place avec une pastille à ses initiales, plutôt qu'un
/// carré vide ou une image manquante.
class OperatorBadge extends StatelessWidget {
  const OperatorBadge({super.key, required this.network, this.size = 46});

  final String network;

  /// Le côté du carré, en pixels logiques : pleine taille dans la liste
  /// des opérateurs, réduite sur le pavé « Mobile Money » qui les
  /// annonce tous les trois.
  final double size;

  /// Les réseaux dont le logo est au dépôt. Une image absente ne se
  /// devine pas à l'exécution : Flutter afficherait une erreur de rendu.
  static const Set<String> logoNetworks = {
    'mtn_momo',
    'moov_flooz',
    'celtiis_cash',
    'wave',
    'orange_money',
    'tmoney',
  };

  /// Le logo à employer pour [network], ou `null` s'il n'y en a pas.
  ///
  /// Le serveur suffixe les réseaux par pays (`mtn_momo_ci`,
  /// `moov_flooz_tg`) pour éviter un champ `payer_country` séparé. La
  /// marque, elle, est la même d'un pays à l'autre : on retire donc le
  /// suffixe avant de chercher l'image, plutôt que de livrer trois fois
  /// le même logo sous trois noms.
  static String? logoFor(String network) {
    if (logoNetworks.contains(network)) return network;

    for (final suffix in const ['_bj', '_ci', '_tg']) {
      if (!network.endsWith(suffix)) continue;

      final base = network.substring(0, network.length - suffix.length);
      if (logoNetworks.contains(base)) return base;
    }

    return null;
  }

  /// Les initiales du réseau : « MTN », « MO », « CE »…
  String get _initials {
    final brand = mobileMoneyLabel(network).trim();
    if (brand.isEmpty) return '?';

    final first = brand.split(' ').first;
    return first.length <= 3
        ? first.toUpperCase()
        : first.substring(0, 2).toUpperCase();
  }

  /// Les marques dont l'image porte déjà son fond.
  static const _ownsBackground = {'mtn_momo', 'moov_flooz', 'celtiis_cash'};

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    final logo = logoFor(network);

    // Les logos des trois opérateurs apportent leur propre fond : ils
    // remplissent la vignette, sans blanc ni liseré autour.
    //
    // C'est l'avenant de co-marquage MTN qui l'a imposé le premier, et
    // il n'y avait pas de raison de traiter Moov et Celtiis autrement :
    // encadrer deux marques sur trois faisait trois vignettes qui ne se
    // ressemblaient pas.
    if (_ownsBackground.contains(logo)) {
      return ClipRRect(
        borderRadius: BorderRadius.circular(AppRadius.sm),
        child: Image.asset(
          'assets/images/operators/$logo.png',
          width: size,
          height: size,
          fit: BoxFit.cover,
        ),
      );
    }

    if (logo != null) {
      return Container(
        width: size,
        height: size,
        decoration: BoxDecoration(
          // Le blanc derrière le logo : les trois marques portent leur
          // propre fond, et le MTN — plus large que haut — laisserait
          // sinon voir le gris de la tuile au-dessus et en dessous.
          color: AppColors.white,
          borderRadius: BorderRadius.circular(AppRadius.sm),
          border: Border.all(color: koraColors.line),
        ),
        clipBehavior: Clip.antiAlias,
        child: Padding(
          padding: const EdgeInsets.all(3),
          child: Image.asset(
            'assets/images/operators/$logo.png',
            fit: BoxFit.contain,
          ),
        ),
      );
    }

    return Container(
      width: size,
      height: size,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: koraColors.line,
        borderRadius: BorderRadius.circular(AppRadius.sm),
      ),
      child: Text(
        _initials,
        style: TextStyle(
          color: koraColors.textPrimary,
          fontSize: 13,
          fontWeight: FontWeight.w900,
          letterSpacing: -0.2,
        ),
      ),
    );
  }
}
