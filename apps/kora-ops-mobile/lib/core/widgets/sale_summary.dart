import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

/// Les briques du **récapitulatif** de vente guichet, reprises
/// de l'écran « Récapitulatif » de l'app passager : la carte bleu nuit du
/// voyage, une ligne par voyageur avec son siège, puis le détail du prix
/// jusqu'au total en grand.
///
/// Monde design-system (voir le README du thème) : ce fichier n'importe
/// pas le thème maison.

/// Titre de section, avec une action discrète à droite (« Modifier »).
class SaleSectionTitle extends StatelessWidget {
  const SaleSectionTitle({
    required this.title,
    this.actionLabel,
    this.onAction,
    super.key,
  });

  final String title;
  final String? actionLabel;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.only(top: 18, bottom: 8),
      child: Row(
        children: <Widget>[
          Expanded(
            child: Text(
              title.toUpperCase(),
              style: AppTextStyles.caption(
                colors.textMuted,
              ).copyWith(fontWeight: FontWeight.w900, letterSpacing: 0.9),
            ),
          ),
          if (actionLabel != null && onAction != null)
            GestureDetector(
              onTap: onAction,
              behavior: HitTestBehavior.opaque,
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: 4),
                child: Text(
                  actionLabel!,
                  style: AppTextStyles.caption(
                    AppColors.digital,
                  ).copyWith(fontWeight: FontWeight.w800),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

/// La carte bleu nuit du voyage : gamme ou canal en pastille dorée,
/// sièges, trajet en grand, date et heure, point de montée.
class SaleTripCard extends StatelessWidget {
  const SaleTripCard({
    required this.tagLabel,
    required this.seatCodes,
    required this.origin,
    required this.destination,
    required this.whenLabel,
    this.boardingLabel,
    super.key,
  });

  final String tagLabel;
  final List<String> seatCodes;
  final String origin;
  final String destination;

  /// « Jeudi 11 déc. · 14:00 ».
  final String whenLabel;

  /// « Montée à Bohicon » — le lieu où le voyageur prend le bus.
  final String? boardingLabel;

  @override
  Widget build(BuildContext context) {
    final String seats = seatCodes.join(' · ');

    return KoraCard(
      variant: KoraCardVariant.navy,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              KoraTag(label: tagLabel, variant: KoraTagVariant.gold),
              if (seats.isNotEmpty)
                Flexible(
                  child: Text(
                    seatCodes.length > 1 ? 'Sièges $seats' : 'Siège $seats',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    textAlign: TextAlign.right,
                    style: TextStyle(
                      color: AppColors.white.withValues(alpha: 0.8),
                      fontSize: 11,
                    ),
                  ),
                ),
            ],
          ),
          const SizedBox(height: 18),
          Text(
            '$origin → $destination',
            style: const TextStyle(
              color: AppColors.white,
              fontSize: 19,
              fontWeight: FontWeight.w900,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            whenLabel,
            style: TextStyle(
              color: AppColors.white.withValues(alpha: 0.7),
              fontSize: 12,
            ),
          ),
          if (boardingLabel != null) ...<Widget>[
            const SizedBox(height: 2),
            Text(
              boardingLabel!,
              style: TextStyle(
                color: AppColors.white.withValues(alpha: 0.7),
                fontSize: 12,
              ),
            ),
          ],
        ],
      ),
    );
  }
}

/// Un voyageur du récapitulatif.
class SalePassenger {
  const SalePassenger({
    required this.name,
    required this.phone,
    required this.seatCode,
  });

  final String name;
  final String phone;
  final String seatCode;
}

/// Une ligne par voyageur : nom, téléphone, siège en pastille dorée.
class SalePassengersCard extends StatelessWidget {
  const SalePassengersCard({required this.passengers, super.key});

  final List<SalePassenger> passengers;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return KoraCard(
      padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
      child: Column(
        children: <Widget>[
          for (int i = 0; i < passengers.length; i++)
            Container(
              constraints: const BoxConstraints(minHeight: 52),
              decoration: BoxDecoration(
                border: i == passengers.length - 1
                    ? null
                    : Border(bottom: BorderSide(color: colors.line)),
              ),
              child: Row(
                children: <Widget>[
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      mainAxisSize: MainAxisSize.min,
                      children: <Widget>[
                        Text(
                          passengers[i].name,
                          maxLines: 1,
                          overflow: TextOverflow.ellipsis,
                          style: TextStyle(
                            color: colors.textPrimary,
                            fontSize: 13,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        if (passengers[i].phone.isNotEmpty) ...<Widget>[
                          const SizedBox(height: 2),
                          Text(
                            passengers[i].phone,
                            style: TextStyle(
                              color: colors.textMuted,
                              fontSize: 11,
                            ),
                          ),
                        ],
                      ],
                    ),
                  ),
                  const SizedBox(width: AppSpacing.sm),
                  if (passengers[i].seatCode.isNotEmpty)
                    KoraTag(
                      label: passengers[i].seatCode,
                      variant: KoraTagVariant.gold,
                    ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}

/// Le détail du prix, ligne à ligne, jusqu'au total en grand. Tous les
/// montants viennent du serveur : cette carte ne calcule rien.
class SalePriceCard extends StatelessWidget {
  const SalePriceCard({
    required this.ticketsLabel,
    required this.subtotal,
    required this.total,
    this.unitPrice,
    this.reference,
    this.discounts = const <SalePriceDiscount>[],
    super.key,
  });

  /// « 2 billets Standard ».
  final String ticketsLabel;
  final String subtotal;

  /// Prix d'une place, montré dès qu'il y en a plusieurs.
  final String? unitPrice;
  final String total;

  /// Référence de la réservation, quand le serveur l'a déjà créée.
  final String? reference;

  /// Remises accordées par le serveur (« Remise groupe »), montrées entre
  /// le sous-total et le total, comme sur OPS Web.
  final List<SalePriceDiscount> discounts;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      child: Column(
        children: <Widget>[
          _PriceRow(label: ticketsLabel, value: subtotal),
          if (unitPrice != null) ...<Widget>[
            const Divider(height: 26),
            _PriceRow(label: 'Prix unitaire', value: unitPrice!),
          ],
          for (final SalePriceDiscount discount in discounts) ...<Widget>[
            const Divider(height: 26),
            _PriceRow(label: discount.label, value: '−${discount.amount}'),
          ],
          if (reference != null) ...<Widget>[
            const Divider(height: 26),
            _PriceRow(label: 'Réservation', value: reference!),
          ],
          const Divider(height: 26),
          _PriceRow(label: 'Total à encaisser', value: total, isTotal: true),
        ],
      ),
    );
  }
}

/// Une remise du détail du prix : son libellé et son montant formaté.
class SalePriceDiscount {
  const SalePriceDiscount({required this.label, required this.amount});

  final String label;
  final String amount;
}

class _PriceRow extends StatelessWidget {
  const _PriceRow({
    required this.label,
    required this.value,
    this.isTotal = false,
  });

  final String label;
  final String value;
  final bool isTotal;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      crossAxisAlignment: CrossAxisAlignment.end,
      children: <Widget>[
        Flexible(
          child: Text(
            label,
            style: isTotal
                ? TextStyle(
                    color: colors.textPrimary,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
                  )
                : AppTextStyles.body(colors.textMuted),
          ),
        ),
        const SizedBox(width: AppSpacing.md),
        Text(
          value,
          style: isTotal
              ? TextStyle(
                  color: colors.textPrimary,
                  fontSize: 23,
                  fontWeight: FontWeight.w900,
                  letterSpacing: -0.69,
                )
              : TextStyle(
                  color: colors.textPrimary,
                  fontSize: 13,
                  fontWeight: FontWeight.w800,
                ),
        ),
      ],
    );
  }
}

/// « Jeudi 11 déc. · 14:00 ».
String saleWhenLabel(DateTime d) {
  const List<String> days = <String>[
    'Lundi',
    'Mardi',
    'Mercredi',
    'Jeudi',
    'Vendredi',
    'Samedi',
    'Dimanche',
  ];
  const List<String> months = <String>[
    'janv.',
    'févr.',
    'mars',
    'avr.',
    'mai',
    'juin',
    'juil.',
    'août',
    'sept.',
    'oct.',
    'nov.',
    'déc.',
  ];
  final String hh = d.hour.toString().padLeft(2, '0');
  final String mm = d.minute.toString().padLeft(2, '0');

  return '${days[d.weekday - 1]} ${d.day} ${months[d.month - 1]} · $hh:$mm';
}
