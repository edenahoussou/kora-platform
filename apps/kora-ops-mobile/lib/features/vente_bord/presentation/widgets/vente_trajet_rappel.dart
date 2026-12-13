import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';

/// Le trajet retenu, rappelé en tête des étapes suivantes.
///
/// Une vente se décide en quelques secondes, souvent interrompue : le
/// convoyeur doit pouvoir vérifier d'un regard ce qu'il est en train de
/// vendre, sans remonter d'un écran.
class VenteTrajetRappel extends StatelessWidget {
  const VenteTrajetRappel({
    required this.origin,
    required this.destination,
    this.seatCode,
    super.key,
  });

  final String? origin;
  final String? destination;
  final String? seatCode;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.symmetric(
        horizontal: AppSpacing.md,
        vertical: AppSpacing.sm,
      ),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: koraColors.line),
      ),
      child: Row(
        children: <Widget>[
          const Icon(
            Icons.directions_bus_filled_rounded,
            size: 18,
            color: AppColors.gold,
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text.rich(
              TextSpan(
                children: <InlineSpan>[
                  TextSpan(
                    text: origin ?? '—',
                    style: AppTextStyles.titleMedium(koraColors.textPrimary),
                  ),
                  TextSpan(
                    text: '  →  ',
                    style: AppTextStyles.body(koraColors.textMuted),
                  ),
                  TextSpan(
                    text: destination ?? '—',
                    style: AppTextStyles.titleMedium(koraColors.textPrimary),
                  ),
                ],
              ),
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
            ),
          ),
          if (seatCode != null) ...<Widget>[
            const SizedBox(width: AppSpacing.sm),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 3),
              decoration: BoxDecoration(
                color: AppColors.gold.withValues(alpha: 0.16),
                borderRadius: BorderRadius.circular(AppRadius.pill),
              ),
              child: Text(
                seatCode!,
                style: AppTextStyles.caption(
                  AppColors.gold,
                ).copyWith(fontWeight: FontWeight.w800),
              ),
            ),
          ],
        ],
      ),
    );
  }
}
