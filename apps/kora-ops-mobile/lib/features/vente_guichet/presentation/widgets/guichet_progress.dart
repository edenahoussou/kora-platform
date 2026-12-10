import 'package:flutter/material.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/kora_colors.dart';
import '../cubit/guichet_sale_cubit.dart';

/// Où l'on en est dans la vente guichet — même grammaire que la
/// progression du parcours d'achat voyageur (surtitre, étape, rang, fil
/// doré). Monde ops (comme le reste de l'ossature de page).
class GuichetProgress extends StatelessWidget {
  const GuichetProgress({required this.step, super.key});

  final GuichetSaleStep step;

  static const int _total = 6;

  static int? rankOf(GuichetSaleStep step) => switch (step) {
        GuichetSaleStep.departures => 1,
        GuichetSaleStep.detail => 2,
        GuichetSaleStep.seat => 3,
        GuichetSaleStep.traveller => 4,
        GuichetSaleStep.fare => 5,
        GuichetSaleStep.settlement => 5,
        GuichetSaleStep.issued => _total,
      };

  static String labelOf(GuichetSaleStep step) => switch (step) {
        GuichetSaleStep.departures => 'Les départs',
        GuichetSaleStep.detail => 'Le voyage',
        GuichetSaleStep.seat => 'La place',
        GuichetSaleStep.traveller => 'Le voyageur',
        GuichetSaleStep.fare => 'Le tarif',
        GuichetSaleStep.settlement => 'Le paiement',
        GuichetSaleStep.issued => 'Le billet',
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
              'VENTE GUICHET',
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
