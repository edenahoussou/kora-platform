import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';

/// La somme en jeu, posée comme les bandeaux KORA : aplat navy, halo
/// bleu, trait doré incliné.
///
/// Un seul bloc porte le montant dans tout le parcours — tarif,
/// encaissement, billet. Le convoyeur retrouve la même chose au même
/// endroit, et le chiffre reste le plus gros élément de l'écran.
class VenteMontantCard extends StatelessWidget {
  const VenteMontantCard({
    required this.label,
    required this.amount,
    this.footnote,
    this.badge,
    super.key,
  });

  /// Ce que le montant désigne (« À encaisser », « Place 12A retenue »).
  final String label;

  /// Déjà mis en forme — voir `formatMontant`.
  final String amount;

  /// Ligne discrète sous le montant (une référence, un statut).
  final String? footnote;

  /// Pastille dorée à droite (« Confirmé »).
  final Widget? badge;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return DecoratedBox(
      // En thème sombre le fond de l'écran est lui aussi navy : sans ce
      // filet, la carte n'aurait plus de bords.
      position: DecorationPosition.foreground,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: koraColors.line),
      ),
      child: ClipRRect(
        borderRadius: BorderRadius.circular(AppRadius.lg),
        child: ColoredBox(
          color: AppColors.kora,
          child: Stack(
            children: <Widget>[
              const Positioned.fill(
                child: DecoratedBox(
                  decoration: BoxDecoration(
                    gradient: RadialGradient(
                      center: Alignment(0.84, -1),
                      radius: 0.78,
                      colors: <Color>[Color(0x7A0057B8), Colors.transparent],
                    ),
                  ),
                ),
              ),
              Positioned(
                right: -42,
                bottom: 20,
                child: Transform.rotate(
                  angle: -23 * math.pi / 180,
                  child: Container(
                    width: 150,
                    height: 3,
                    decoration: BoxDecoration(
                      color: AppColors.gold,
                      borderRadius: BorderRadius.circular(AppRadius.pill),
                    ),
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(AppSpacing.md),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: <Widget>[
                    Row(
                      children: <Widget>[
                        Expanded(
                          child: Text(
                            label.toUpperCase(),
                            style: AppTextStyles.eyebrow(AppColors.gold),
                          ),
                        ),
                        if (badge != null) badge!,
                      ],
                    ),
                    const SizedBox(height: AppSpacing.xs),
                    Text(
                      amount,
                      style: AppTextStyles.heading1(AppColors.white),
                    ),
                    if (footnote != null) ...<Widget>[
                      const SizedBox(height: AppSpacing.xs),
                      Text(
                        footnote!,
                        style: TextStyle(
                          color: AppColors.white.withValues(alpha: 0.62),
                          fontSize: 11,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
