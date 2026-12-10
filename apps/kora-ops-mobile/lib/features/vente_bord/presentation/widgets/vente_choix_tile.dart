import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';

/// Une ligne qu'on choisit : un arrêt, un mode d'encaissement.
///
/// **La sélection se marque par l'or, pas par le fond.** La première
/// version teintait la carte choisie en navy — invisible en thème sombre,
/// où le fond de l'écran est déjà bleu nuit : seule la coche distinguait
/// l'arrêt retenu. Un filet doré et une pastille pleine se voient dans les
/// deux thèmes, et à bout de bras dans un bus qui roule.
class VenteChoixTile extends StatelessWidget {
  const VenteChoixTile({
    required this.title,
    required this.selected,
    required this.onTap,
    this.subtitle,
    this.icon,
    this.trailing,
    super.key,
  });

  final String title;
  final String? subtitle;
  final IconData? icon;
  final bool selected;
  final VoidCallback onTap;

  /// Complément aligné à droite, avant la pastille (un montant, un délai).
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: Material(
        color: Colors.transparent,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        child: InkWell(
          borderRadius: BorderRadius.circular(AppRadius.lg),
          onTap: onTap,
          child: AnimatedContainer(
            duration: const Duration(milliseconds: 140),
            padding: const EdgeInsets.all(AppSpacing.md),
            decoration: BoxDecoration(
              color: koraColors.surface,
              borderRadius: BorderRadius.circular(AppRadius.lg),
              border: Border.all(
                color: selected ? AppColors.gold : koraColors.line,
                width: selected ? 2 : 1,
              ),
              boxShadow: <BoxShadow>[
                BoxShadow(
                  color: selected
                      ? AppColors.gold.withValues(alpha: 0.18)
                      : koraColors.shadow,
                  blurRadius: selected ? 16 : 20,
                  offset: const Offset(0, 8),
                ),
              ],
            ),
            child: Row(
              children: <Widget>[
                if (icon != null) ...<Widget>[
                  Container(
                    width: 38,
                    height: 38,
                    alignment: Alignment.center,
                    decoration: BoxDecoration(
                      color: selected
                          ? AppColors.gold.withValues(alpha: 0.16)
                          : koraColors.background,
                      borderRadius: BorderRadius.circular(AppRadius.md),
                    ),
                    child: Icon(
                      icon,
                      size: 19,
                      color: selected ? AppColors.gold : koraColors.textMuted,
                    ),
                  ),
                  const SizedBox(width: AppSpacing.sm),
                ],
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: <Widget>[
                      Text(
                        title,
                        style: AppTextStyles.titleMedium(
                          koraColors.textPrimary,
                        ),
                      ),
                      if (subtitle != null) ...<Widget>[
                        const SizedBox(height: 2),
                        Text(
                          subtitle!,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                      ],
                    ],
                  ),
                ),
                if (trailing != null) ...<Widget>[
                  const SizedBox(width: AppSpacing.sm),
                  trailing!,
                ],
                const SizedBox(width: AppSpacing.sm),
                _Pastille(selected: selected, koraColors: koraColors),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Pleine et dorée quand c'est choisi, simple contour sinon : la
/// différence se lit sans avoir à comparer deux lignes entre elles.
class _Pastille extends StatelessWidget {
  const _Pastille({required this.selected, required this.koraColors});

  final bool selected;
  final KoraColors koraColors;

  @override
  Widget build(BuildContext context) {
    return AnimatedContainer(
      duration: const Duration(milliseconds: 140),
      width: 22,
      height: 22,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        shape: BoxShape.circle,
        color: selected ? AppColors.gold : Colors.transparent,
        border: Border.all(
          color: selected ? AppColors.gold : koraColors.line,
          width: 1.6,
        ),
      ),
      child: selected
          ? const Icon(Icons.check_rounded, size: 14, color: AppColors.kora)
          : null,
    );
  }
}
