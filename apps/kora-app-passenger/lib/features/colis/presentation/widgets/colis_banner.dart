import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/utils/title_color.dart';

/// Le bandeau navy qui ouvre les écrans de confirmation du parcours.
///
/// Trois écrans le partagent — pré-enregistrement, devis, paiement — et
/// chacun doit annoncer d'un coup d'œil où en est le dossier. Une
/// pastille, un titre, une phrase.
class ColisBanner extends StatelessWidget {
  const ColisBanner({
    super.key,
    required this.tag,
    required this.caption,
    required this.title,
    required this.text,
    this.tagVariant = KoraTagVariant.gold,
    this.icon,
  });

  final String tag;

  /// Le guichet concerné, aligné à droite de la pastille.
  final String caption;

  final String title;
  final String text;
  final KoraTagVariant tagVariant;

  /// Le pictogramme posé sur une tuile dorée, à gauche du bandeau — la
  /// balance d'une pesée, par exemple. La maquette s'en sert pour dire
  /// de quel geste l'écran rend compte, avant même son titre.
  final IconData? icon;

  @override
  Widget build(BuildContext context) => KoraCard(
    // La carte navy du design system, et non un conteneur peint à la
    // main : l'arrondi, l'ombre et le comportement en thème sombre y
    // sont ceux de toutes les cartes bleues de l'app.
    variant: KoraCardVariant.navy,
    padding: const EdgeInsets.all(AppSpacing.md),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      mainAxisSize: MainAxisSize.min,
      children: [
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (icon case final icon?) ...[
              Container(
                width: 40,
                height: 40,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: AppColors.gold,
                  borderRadius: BorderRadius.circular(AppRadius.sm),
                ),
                child: Icon(icon, size: 22, color: AppColors.kora),
              ),
              const SizedBox(width: 12),
            ],
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  KoraTag(label: tag, variant: tagVariant),
                  const SizedBox(height: 8),
                  Text(
                    title,
                    style: const TextStyle(
                      color: AppColors.white,
                      fontSize: 19,
                      height: 1.15,
                      fontWeight: FontWeight.w900,
                    ),
                  ),
                ],
              ),
            ),
          ],
        ),
        const SizedBox(height: 10),
        Text(
          text,
          style: TextStyle(
            color: AppColors.white.withValues(alpha: 0.72),
            fontSize: 12,
            height: 1.4,
          ),
        ),
        // Le guichet sur sa propre ligne, avec son pictogramme.
        //
        // Il partageait la ligne de la pastille, calé à droite et coupé
        // au premier mot de trop : « Comptoir KORA Hub Gare… » ne dit
        // pas où se présenter. C'est l'information qu'on relit au
        // moment de partir, elle mérite sa ligne.
        if (caption.isNotEmpty) ...[
          const SizedBox(height: 12),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 8),
            decoration: BoxDecoration(
              color: AppColors.white.withValues(alpha: 0.08),
              borderRadius: BorderRadius.circular(AppRadius.base),
            ),
            child: Row(
              children: [
                const Icon(
                  Icons.storefront_outlined,
                  size: 15,
                  color: AppColors.gold,
                ),
                const SizedBox(width: 7),
                Expanded(
                  child: Text(
                    caption,
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: TextStyle(
                      color: AppColors.white.withValues(alpha: 0.85),
                      fontSize: 12,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
              ],
            ),
          ),
        ],
      ],
    ),
  );
}

/// Une ligne de montant : son intitulé à gauche, sa valeur à droite.
///
/// Le total se distingue par sa graisse et sa taille, comme au
/// récapitulatif Bus : une addition se relit du bas vers le haut.
class ColisAmountRow extends StatelessWidget {
  const ColisAmountRow({
    super.key,
    required this.label,
    required this.value,
    this.isTotal = false,
    this.valueColor,
    this.onNavy = false,
  });

  final String label;
  final String value;
  final bool isTotal;

  /// La couleur de la valeur, quand elle n'est pas un montant — « Offerte »
  /// se dit en vert sur la maquette, et non dans le bleu des sommes dues.
  final Color? valueColor;

  /// La rangée est posée sur une card marine : le graphite et le bleu
  /// KORA y seraient illisibles. Le libellé passe en blanc atténué, la
  /// valeur en blanc, et le total en doré — la même grammaire que les
  /// cards marine du billet.
  final bool onNavy;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;
    final labelColor = onNavy
        ? AppColors.white.withValues(alpha: isTotal ? 0.85 : 0.65)
        : null;

    return Row(
      crossAxisAlignment: CrossAxisAlignment.end,
      children: [
        Expanded(
          child: Text(
            label,
            style: isTotal
                ? TextStyle(
                    color: labelColor ?? context.koraTitleColor,
                    fontSize: 14,
                    fontWeight: FontWeight.w900,
                  )
                : AppTextStyles.body(labelColor ?? koraColors.textMuted),
          ),
        ),
        const SizedBox(width: 10),
        Text(
          value,
          style: TextStyle(
            color:
                valueColor ??
                (onNavy
                    ? (isTotal ? AppColors.gold : AppColors.white)
                    : context.koraTitleColor),
            fontSize: isTotal ? 20 : 13,
            fontWeight: isTotal ? FontWeight.w900 : FontWeight.w800,
          ),
        ),
      ],
    );
  }
}
