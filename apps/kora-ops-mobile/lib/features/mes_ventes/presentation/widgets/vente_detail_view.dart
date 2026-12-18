import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../vente_guichet/domain/entities/guichet_sale_outcome.dart';
import '../../../vente_guichet/presentation/widgets/guichet_billet_view.dart'
    show GuichetTicketTile;
import '../../../vente_guichet/presentation/widgets/guichet_paiement_view.dart'
    show guichetMoney;
import '../../domain/entities/counter_sale.dart';
import 'ticket_actions.dart';
import 'vente_format.dart';

/// Le détail d'une vente : ce qui a été vendu, puis les billets (QR et
/// code court) à remontrer au voyageur.
class VenteDetailView extends StatefulWidget {
  const VenteDetailView({
    super.key,
    required this.sale,
    required this.loadTickets,
  });

  final CounterSale sale;
  final Future<Result<List<GuichetTicket>>> Function(String reservationUuid)
  loadTickets;

  @override
  State<VenteDetailView> createState() => _VenteDetailViewState();
}

class _VenteDetailViewState extends State<VenteDetailView> {
  List<GuichetTicket>? _tickets;
  String? _error;
  bool _loading = false;

  @override
  void initState() {
    super.initState();
    if (widget.sale.status.isCollected) unawaited(_load());
  }

  Future<void> _load() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    final Result<List<GuichetTicket>> result = await widget.loadTickets(
      widget.sale.reservationUuid,
    );
    if (!mounted) return;
    setState(() {
      _loading = false;
      result.when(
        onSuccess: (List<GuichetTicket> tickets) => _tickets = tickets,
        onFailure: (Failure failure) => _error = failure.message,
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    final CounterSale sale = widget.sale;
    final KoraColors colors = context.koraColors;
    final List<GuichetTicket> tickets = _tickets ?? const <GuichetTicket>[];

    return ListView(
      padding: const EdgeInsets.only(bottom: AppSpacing.xl),
      children: <Widget>[
        _Summary(sale: sale),
        const SizedBox(height: AppSpacing.md),
        if (!sale.status.isCollected)
          _Note(
            text: switch (sale.status) {
              CounterSaleStatus.awaitingPayment =>
                'Cette vente n’est pas encore payée : aucun billet n’est '
                    'émis. Sans paiement, les places seront remises en vente.',
              CounterSaleStatus.cancelled =>
                'Vente annulée : ses billets ne sont plus valables.',
              _ => 'Places relâchées sans paiement : aucun billet émis.',
            },
          )
        else if (tickets.isNotEmpty)
          for (final GuichetTicket ticket in tickets) ...<Widget>[
            GuichetTicketTile(
              ticket: ticket,
              unitAmount: sale.totalAmount ~/ tickets.length,
              currency: sale.currency,
              actions: TicketActionsBar(
                onAction: (TicketAction action) =>
                    unawaited(runTicketAction(context, sale, ticket, action)),
              ),
            ),
            const SizedBox(height: AppSpacing.md),
          ]
        else
          KoraCard(
            variant: KoraCardVariant.mist,
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: <Widget>[
                if (_loading)
                  const Center(child: KoraLoadingIndicator())
                else
                  Text(
                    _error ??
                        'Les billets apparaissent ici dès que le serveur les '
                            'a émis.',
                    textAlign: TextAlign.center,
                    style: AppTextStyles.body(colors.textMuted),
                  ),
                const SizedBox(height: AppSpacing.md),
                KoraButton(
                  label: 'Actualiser les billets',
                  variant: KoraButtonVariant.secondary,
                  onPressed: _loading ? null : () => unawaited(_load()),
                ),
              ],
            ),
          ),
      ],
    );
  }
}

class _Summary extends StatelessWidget {
  const _Summary({required this.sale});

  final CounterSale sale;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      variant: KoraCardVariant.navy,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              KoraTag(
                label: ventesStatusLabel(sale.status),
                variant: KoraTagVariant.gold,
              ),
              Text(
                sale.reference,
                style: TextStyle(
                  color: AppColors.white.withValues(alpha: 0.65),
                  fontSize: 11,
                ),
              ),
            ],
          ),
          const SizedBox(height: 18),
          _Leg(
            label: sale.isRoundTrip ? 'ALLER' : null,
            line: sale.lineLabel,
            departsAt: sale.departsAt,
            seats: sale.seatCodes,
          ),
          if (sale.isRoundTrip) ...<Widget>[
            const SizedBox(height: AppSpacing.md),
            _Leg(
              label: 'RETOUR',
              line: sale.returnLineLabel ?? '',
              departsAt: sale.returnDepartsAt!,
              seats: sale.returnSeatCodes,
            ),
          ],
          Container(
            height: 1,
            margin: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
            color: AppColors.white.withValues(alpha: 0.12),
          ),
          if (sale.travellerNames.isNotEmpty)
            _Line(
              label: sale.travellerNames.length > 1 ? 'Voyageurs' : 'Voyageur',
              value: sale.travellerNames.join('\n'),
            ),
          _Line(label: 'Vendu', value: ventesWhen(sale.soldAt)),
          if (sale.payment != null)
            _Line(
              label: 'Paiement',
              value: <String>[
                sale.payment!.label,
                if (sale.paymentDetail != null &&
                    sale.paymentDetail != sale.payment!.label)
                  sale.paymentDetail!,
              ].join(' · '),
            ),
          const SizedBox(height: AppSpacing.sm),
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              Text(
                sale.status.isCollected ? 'Encaissé' : 'À encaisser',
                style: TextStyle(
                  color: AppColors.white.withValues(alpha: 0.8),
                  fontSize: 13,
                  fontWeight: FontWeight.w700,
                ),
              ),
              Text(
                guichetMoney(sale.totalAmount, sale.currency),
                style: const TextStyle(
                  color: AppColors.white,
                  fontSize: 22,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

class _Leg extends StatelessWidget {
  const _Leg({
    required this.label,
    required this.line,
    required this.departsAt,
    required this.seats,
  });

  final String? label;
  final String line;
  final DateTime departsAt;
  final List<String> seats;

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        if (label != null)
          Text(label!, style: AppTextStyles.eyebrow(AppColors.gold)),
        Text(
          line,
          style: const TextStyle(
            color: AppColors.white,
            fontSize: 19,
            fontWeight: FontWeight.w900,
            letterSpacing: -0.475,
          ),
        ),
        const SizedBox(height: 4),
        Text(
          '${ventesDayMonth(departsAt)} ${departsAt.year} · '
          '${ventesTime(departsAt)}'
          '${seats.isEmpty ? '' : ' · ${seats.length > 1 ? 'Sièges' : 'Siège'} ${seats.join(', ')}'}',
          style: TextStyle(
            color: AppColors.white.withValues(alpha: 0.65),
            fontSize: 12,
          ),
        ),
      ],
    );
  }
}

class _Line extends StatelessWidget {
  const _Line({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          SizedBox(
            width: 88,
            child: Text(
              label,
              style: TextStyle(
                color: AppColors.white.withValues(alpha: 0.65),
                fontSize: 12,
              ),
            ),
          ),
          Expanded(
            child: Text(
              value,
              textAlign: TextAlign.right,
              style: const TextStyle(
                color: AppColors.white,
                fontSize: 13,
                fontWeight: FontWeight.w700,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _Note extends StatelessWidget {
  const _Note({required this.text});

  final String text;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return KoraCard(
      variant: KoraCardVariant.mist,
      child: Text(
        text,
        textAlign: TextAlign.center,
        style: AppTextStyles.body(colors.textMuted),
      ),
    );
  }
}
