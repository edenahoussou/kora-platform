import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/kora_colors.dart';
import '../cubit/onboard_sale_cubit.dart';

/// Où l'on en est dans la vente — même grammaire que la progression du
/// parcours d'achat voyageur : le surtitre, le nom de l'étape, le rang, et
/// un fil doré qui se remplit.
///
/// Un convoyeur qui vend debout, dans un bus en mouvement, doit pouvoir
/// répondre d'un coup d'œil à « combien il m'en reste ».
class VenteProgress extends StatelessWidget {
  const VenteProgress({required this.step, super.key});

  final OnboardSaleStep step;

  static const int _total = 5;

  /// Rang de l'étape, à partir de 1. Les états d'ouverture et de refus
  /// n'en ont pas : rien n'a commencé.
  static int? rankOf(OnboardSaleStep step) => switch (step) {
        OnboardSaleStep.opening || OnboardSaleStep.blocked => null,
        OnboardSaleStep.segment => 1,
        OnboardSaleStep.seat => 2,
        OnboardSaleStep.traveller => 3,
        OnboardSaleStep.fare => 4,
        OnboardSaleStep.settlement => 5,
        OnboardSaleStep.issued => _total,
      };

  static String labelOf(OnboardSaleStep step) => switch (step) {
        OnboardSaleStep.opening => 'Ouverture',
        OnboardSaleStep.blocked => 'Indisponible',
        OnboardSaleStep.segment => 'Le trajet',
        OnboardSaleStep.seat => 'La place',
        OnboardSaleStep.traveller => 'Le voyageur',
        OnboardSaleStep.fare => 'Le tarif',
        OnboardSaleStep.settlement => 'L’encaissement',
        OnboardSaleStep.issued => 'Le billet',
      };

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final int? rank = rankOf(step);
    if (rank == null) return const SizedBox.shrink();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Row(
          children: <Widget>[
            Text(
              'VENTE À BORD',
              style: TextStyle(
                color: koraColors.textMuted,
                fontSize: 9,
                letterSpacing: 0.72,
                fontWeight: FontWeight.w700,
              ),
            ),
            const SizedBox(width: 7),
            Expanded(
              child: Text(
                labelOf(step),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
                style: TextStyle(
                  color: koraColors.textPrimary,
                  fontSize: 10,
                  fontWeight: FontWeight.w800,
                ),
              ),
            ),
            Text(
              '$rank/$_total',
              style: const TextStyle(
                color: AppColors.gold,
                fontSize: 10,
                fontWeight: FontWeight.w800,
              ),
            ),
          ],
        ),
        const SizedBox(height: 8),
        Row(
          children: <Widget>[
            for (int i = 1; i <= _total; i++) ...<Widget>[
              Expanded(
                child: Container(
                  height: 3,
                  decoration: BoxDecoration(
                    borderRadius: BorderRadius.circular(AppRadius.pill),
                    color: i <= rank ? null : koraColors.line,
                    gradient: i <= rank
                        ? const LinearGradient(
                            colors: <Color>[AppColors.gold, Color(0xFFFFD064)],
                          )
                        : null,
                  ),
                ),
              ),
              if (i < _total) const SizedBox(width: 4),
            ],
          ],
        ),
      ],
    );
  }
}
