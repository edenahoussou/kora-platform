import 'dart:math' as math;

import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';

/// Bandeau d'accueil qui ouvre la vente à bord.
///
/// Même composition que les bandeaux KORA de l'app voyageur : aplat navy,
/// halo bleu en haut à droite, trait doré incliné, pastille dorée à
/// gauche, et le carré doré à flèche qui dit que ça mène quelque part.
///
/// [onTap] nul : le bandeau se grise et annonce pourquoi — pas de départ
/// géré, ou compte sans le droit de vendre. Il reste visible pour que le
/// convoyeur sache que la vente existe, au lieu de disparaître sans
/// explication.
class VenteBordBanner extends StatelessWidget {
  const VenteBordBanner({required this.onTap, this.disabledReason, super.key});

  final VoidCallback? onTap;

  /// Pourquoi l'action n'est pas disponible — affiché à la place du
  /// sous-titre.
  final String? disabledReason;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final bool enabled = onTap != null;

    return DecoratedBox(
      // En thème sombre le fond de l'écran est lui aussi bleu KORA :
      // sans ce filet, le bandeau n'aurait plus de bords.
      position: DecorationPosition.foreground,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: koraColors.line),
      ),
      child: Material(
        color: AppColors.kora,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: onTap,
          child: Opacity(
            opacity: enabled ? 1 : 0.55,
            child: Stack(
              children: <Widget>[
                const Positioned.fill(
                  child: DecoratedBox(
                    decoration: BoxDecoration(
                      gradient: RadialGradient(
                        center: Alignment(0.84, -1),
                        radius: 0.75,
                        colors: <Color>[Color(0x7A0057B8), Colors.transparent],
                      ),
                    ),
                  ),
                ),
                Positioned(
                  right: -39,
                  bottom: 17,
                  child: Transform.rotate(
                    angle: -23 * math.pi / 180,
                    child: Container(
                      width: 145,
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
                  child: Row(
                    children: <Widget>[
                      const _TicketBadge(),
                      const SizedBox(width: AppSpacing.md),
                      Expanded(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          mainAxisSize: MainAxisSize.min,
                          children: <Widget>[
                            Text(
                              'KORA BUS',
                              style: AppTextStyles.eyebrow(AppColors.gold),
                            ),
                            const SizedBox(height: 4),
                            const Text(
                              'Vendre un billet à bord',
                              style: TextStyle(
                                color: AppColors.white,
                                fontSize: 14,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            const SizedBox(height: 2),
                            Text(
                              disabledReason ??
                                  'Un voyageur monte en route : '
                                      'place, tarif et billet en quelques pas.',
                              style: TextStyle(
                                color: AppColors.white.withValues(alpha: 0.57),
                                fontSize: 11,
                                height: 1.3,
                              ),
                            ),
                          ],
                        ),
                      ),
                      const SizedBox(width: AppSpacing.sm),
                      Container(
                        width: 27,
                        height: 27,
                        alignment: Alignment.center,
                        decoration: BoxDecoration(
                          color: AppColors.gold,
                          borderRadius: BorderRadius.circular(9),
                        ),
                        child: const Icon(
                          Icons.arrow_forward_rounded,
                          size: 15,
                          color: AppColors.kora,
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// La pastille dorée à gauche — un billet, comme la pastille véhicule du
/// bandeau Ride de l'app voyageur.
class _TicketBadge extends StatelessWidget {
  const _TicketBadge();

  @override
  Widget build(BuildContext context) {
    return Container(
      width: 52,
      height: 38,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: AppColors.gold,
        borderRadius: const BorderRadius.only(
          topLeft: Radius.circular(16),
          topRight: Radius.circular(18),
          bottomLeft: Radius.circular(8),
          bottomRight: Radius.circular(8),
        ),
        boxShadow: <BoxShadow>[
          BoxShadow(
            color: AppColors.gold.withValues(alpha: 0.24),
            offset: const Offset(0, 8),
            blurRadius: 18,
          ),
        ],
      ),
      child: const Icon(
        Icons.confirmation_number_rounded,
        size: 26,
        color: AppColors.kora,
      ),
    );
  }
}
