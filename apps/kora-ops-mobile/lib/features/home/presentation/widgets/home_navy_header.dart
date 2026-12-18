import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../core/widgets/notification_button.dart';

/// En-tête marine incurvé — logo KORA à gauche, avatar/bascule de thème à
/// droite (avec pastille dorée si des opérations de synchro sont en
/// attente), salutation et accroche sur deux lignes.
class HomeNavyHeader extends StatelessWidget {
  const HomeNavyHeader({
    super.key,
    required this.prenom,
    this.headline = 'Votre départ à gérer\nvous attend.',
    this.badge,
    this.bottomSpace = 140,
  });

  final String prenom;

  /// Accroche sur deux lignes, sous la salutation.
  final String headline;

  /// Pastille dorée au-dessus de la salutation (métier, agence), si donnée.
  final String? badge;

  /// Espace navy sous le titre. Large (140) en mode opérationnel pour
  /// accueillir la card « Départ géré » qui chevauche ; compact en mode
  /// guichet, où la carte de recherche remonte juste sous l'en-tête
  /// (comme l'accueil passager).
  final double bottomSpace;

  @override
  Widget build(BuildContext context) {
    return ClipRRect(
      borderRadius: const BorderRadius.only(
        bottomLeft: Radius.circular(32),
        bottomRight: Radius.circular(32),
      ),
      child: Container(
        width: double.infinity,
        padding: EdgeInsets.fromLTRB(
          AppSpacing.md,
          AppSpacing.md,
          AppSpacing.md,
          bottomSpace,
        ),
        decoration: const BoxDecoration(color: AppColors.kora),
        child: Stack(
          clipBehavior: Clip.none,
          children: <Widget>[
            // Décor discret : cercle et diagonale dorée, dans l'esprit de la
            // maquette (simplifié — pas de tracé SVG source disponible).
            Positioned(
              top: -40,
              right: -30,
              child: Container(
                width: 140,
                height: 140,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  border: Border.all(
                    color: AppColors.white.withValues(alpha: 0.06),
                    width: 24,
                  ),
                ),
              ),
            ),
            Positioned(
              bottom: 30,
              right: -20,
              child: Transform.rotate(
                angle: -0.5,
                child: Container(
                  width: 140,
                  height: 3,
                  color: AppColors.gold.withValues(alpha: 0.5),
                ),
              ),
            ),
            Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                SafeArea(
                  bottom: false,
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.spaceBetween,
                    children: <Widget>[
                      Image.asset(
                        'assets/images/kora_logo_light.png',
                        height: 50,
                        fit: BoxFit.contain,
                      ),
                      const NotificationButton(onNavy: true),
                    ],
                  ),
                ),
                const SizedBox(height: AppSpacing.lg),
                if (badge != null) ...<Widget>[
                  Container(
                    padding: const EdgeInsets.symmetric(
                      horizontal: 10,
                      vertical: 4,
                    ),
                    decoration: BoxDecoration(
                      color: AppColors.gold.withValues(alpha: 0.16),
                      borderRadius: BorderRadius.circular(AppRadius.pill),
                    ),
                    child: Text(
                      badge!.toUpperCase(),
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        color: AppColors.gold,
                        fontSize: 11,
                        fontWeight: FontWeight.w800,
                        letterSpacing: 1.1,
                      ),
                    ),
                  ),
                  const SizedBox(height: AppSpacing.sm),
                ],
                Text(
                  'Bonjour $prenom,',
                  style: TextStyle(
                    color: AppColors.white.withValues(alpha: 0.7),
                    fontSize: 14,
                  ),
                ),
                const SizedBox(height: 4),
                Text(
                  headline,
                  style: const TextStyle(
                    color: AppColors.white,
                    fontSize: 26,
                    fontWeight: FontWeight.w800,
                    height: 1.2,
                  ),
                ),
              ],
            ),
          ],
        ),
      ),
    );
  }
}
