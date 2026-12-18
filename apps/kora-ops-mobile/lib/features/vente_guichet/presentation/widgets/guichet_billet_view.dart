import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';
import 'package:qr_flutter/qr_flutter.dart';

import '../../../mes_ventes/domain/entities/counter_sale.dart';
import '../../../mes_ventes/presentation/widgets/ticket_actions.dart';
import '../../domain/entities/guichet_sale_outcome.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_error_note.dart';
import 'guichet_paiement_view.dart' show guichetMoney;

/// Dernière étape, comme l'écran « Billets » de la vente guichet web :
/// paiement confirmé, récapitulatif, puis un billet par voyageur (QR et
/// code court) émis par le serveur. L'émission suit le paiement de
/// quelques secondes ; tant qu'elle n'est pas finie, on l'annonce.
class GuichetBilletView extends StatelessWidget {
  const GuichetBilletView({super.key});

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final KoraColors colors = context.koraColors;
    final GuichetSaleOutcome? outcome = state.outcome;
    if (outcome == null) return const SizedBox.shrink();

    final bool loading = state.busy == GuichetSaleBusy.loadingTickets;
    final bool issued = outcome.tickets.isNotEmpty;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Expanded(
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: <Widget>[
                _ConfirmedBanner(
                  subtitle: issued
                      ? (outcome.tickets.length > 1
                            ? 'Les billets sont prêts.'
                            : 'Le billet est prêt.')
                      : 'Émission des billets en cours…',
                ),
                const SizedBox(height: AppSpacing.md),
                _Summary(outcome: outcome, colors: colors),
                const SizedBox(height: AppSpacing.md),
                if (issued)
                  for (final GuichetTicket ticket
                      in outcome.tickets) ...<Widget>[
                    GuichetTicketTile(
                      ticket: ticket,
                      unitAmount: outcome.totalAmount ~/ outcome.tickets.length,
                      currency: outcome.currency,
                      // Au guichet, la file attend : le billet se
                      // télécharge, s'envoie ou s'imprime d'ici, sans
                      // passer par « Mes ventes ».
                      actions: TicketActionsBar(
                        actions: guichetTicketActions,
                        onAction: (TicketAction action) => unawaited(
                          runTicketAction(
                            context,
                            saleOfOutcome(outcome),
                            ticket,
                            action,
                          ),
                        ),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                  ]
                else
                  _PendingTickets(
                    loading: loading,
                    errorMessage: state.errorMessage,
                    onRetry: () => unawaited(cubit.retryTickets()),
                    colors: colors,
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: <Widget>[
            Expanded(
              child: KoraButton(
                label: 'Terminer',
                variant: KoraButtonVariant.ghost,
                onPressed: () {
                  if (context.canPop()) context.pop();
                },
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: KoraButton(
                label: 'Nouvelle vente',
                onPressed: () => unawaited(cubit.restart()),
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// Les actions proposées sous chaque billet, à l'écran « Billets ».
const List<TicketAction> guichetTicketActions = <TicketAction>[
  TicketAction.download,
  TicketAction.whatsapp,
  TicketAction.print,
];

/// La vente que les actions sur billet attendent (texte WhatsApp,
/// impression thermique), relue depuis le résultat de la vente.
CounterSale saleOfOutcome(GuichetSaleOutcome outcome) => CounterSale(
  reservationUuid: outcome.reservationUuid,
  reference: outcome.reference,
  status: CounterSaleStatus.paid,
  totalAmount: outcome.totalAmount,
  currency: outcome.currency,
  lineLabel: outcome.lineLabel,
  departsAt: outcome.departsAt,
  soldAt: outcome.issuedAt,
  seatCodes: outcome.seatCodes,
  returnLineLabel: outcome.returnLineLabel,
  returnDepartsAt: outcome.returnDepartsAt,
  returnSeatCodes: outcome.returnSeatCodes,
);

class _ConfirmedBanner extends StatelessWidget {
  const _ConfirmedBanner({required this.subtitle});

  final String subtitle;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: AppColors.kora,
        borderRadius: BorderRadius.circular(AppRadius.lg),
      ),
      child: Row(
        children: <Widget>[
          Container(
            width: 44,
            height: 44,
            decoration: const BoxDecoration(
              color: Colors.white,
              shape: BoxShape.circle,
            ),
            child: const Icon(
              Icons.check_circle_rounded,
              color: AppColors.kora,
              size: 28,
            ),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  'VENTE GUICHET',
                  style: AppTextStyles.caption(
                    Colors.white.withValues(alpha: 0.65),
                  ).copyWith(fontWeight: FontWeight.w800, letterSpacing: 1.4),
                ),
                const SizedBox(height: 2),
                Text(
                  'Paiement confirmé',
                  style: AppTextStyles.titleMedium(Colors.white),
                ),
                const SizedBox(height: 2),
                Text(
                  subtitle,
                  style: AppTextStyles.caption(
                    Colors.white.withValues(alpha: 0.75),
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Summary extends StatelessWidget {
  const _Summary({required this.outcome, required this.colors});

  final GuichetSaleOutcome outcome;
  final KoraColors colors;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          _Line(
            label: 'Réservation',
            value: outcome.reference,
            colors: colors,
            strong: true,
          ),
          const Divider(height: AppSpacing.lg),
          _Line(
            label: outcome.isRoundTrip ? 'Aller' : 'Trajet',
            value: outcome.lineLabel,
            colors: colors,
          ),
          const SizedBox(height: AppSpacing.sm),
          _Line(
            label: 'Départ',
            value: guichetDateTime(outcome.departsAt),
            colors: colors,
          ),
          const SizedBox(height: AppSpacing.sm),
          _Line(
            label: 'Sièges',
            value: outcome.seatCodes.join(' · '),
            colors: colors,
          ),
          if (outcome.returnDepartsAt case final DateTime returnAt) ...<Widget>[
            const Divider(height: AppSpacing.lg),
            _Line(
              label: 'Retour',
              value: outcome.returnLineLabel ?? '—',
              colors: colors,
            ),
            const SizedBox(height: AppSpacing.sm),
            _Line(
              label: 'Départ',
              value: guichetDateTime(returnAt),
              colors: colors,
            ),
            const SizedBox(height: AppSpacing.sm),
            _Line(
              label: 'Sièges',
              value: outcome.returnSeatCodes.join(' · '),
              colors: colors,
            ),
          ],
          const SizedBox(height: AppSpacing.sm),
          _Line(
            label: 'Montant encaissé',
            value: guichetMoney(outcome.totalAmount, outcome.currency),
            colors: colors,
            strong: true,
          ),
        ],
      ),
    );
  }
}

/// Un billet : voyageur, siège, QR signé par le serveur et code court.
/// Un billet émis : voyageur, siège, QR signé et code court. Repris par
/// « Mes ventes » pour remontrer un billet vendu.
class GuichetTicketTile extends StatelessWidget {
  const GuichetTicketTile({
    super.key,
    required this.ticket,
    required this.unitAmount,
    required this.currency,
    this.actions,
  });

  final GuichetTicket ticket;

  /// Boutons d'action du billet (télécharger, WhatsApp, imprimer…),
  /// affichés dans la carte, sous le code : chaque billet garde les siens,
  /// même quand la vente en compte plusieurs.
  final Widget? actions;

  /// Prix d'un billet (total de la vente ÷ nombre de billets).
  final int unitAmount;
  final String currency;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return KoraCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          Row(
            children: <Widget>[
              const Icon(
                Icons.confirmation_number_rounded,
                color: AppColors.kora,
                size: 20,
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  ticket.passengerName.isEmpty
                      ? 'Voyageur'
                      : ticket.passengerName,
                  style: AppTextStyles.titleMedium(colors.textPrimary),
                ),
              ),
              if (ticket.seatCode.isNotEmpty)
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 10,
                    vertical: 4,
                  ),
                  decoration: BoxDecoration(
                    color: AppColors.gold.withValues(alpha: 0.18),
                    borderRadius: BorderRadius.circular(AppRadius.sm),
                  ),
                  child: Text(
                    'Siège ${ticket.seatCode}',
                    style: AppTextStyles.caption(
                      AppColors.kora,
                    ).copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          Center(
            child: ticket.qrCode.isEmpty
                ? Container(
                    width: 180,
                    height: 180,
                    alignment: Alignment.center,
                    decoration: BoxDecoration(
                      border: Border.all(color: colors.line),
                      borderRadius: BorderRadius.circular(AppRadius.md),
                    ),
                    child: Text(
                      'QR indisponible',
                      style: AppTextStyles.caption(colors.textMuted),
                    ),
                  )
                : Container(
                    padding: const EdgeInsets.all(8),
                    color: Colors.white,
                    child: QrImageView(
                      data: ticket.qrCode,
                      size: 180,
                      backgroundColor: Colors.white,
                    ),
                  ),
          ),
          const SizedBox(height: AppSpacing.md),
          _Line(
            label: 'Code court',
            value: ticket.shortCode.isEmpty ? '—' : ticket.shortCode,
            colors: colors,
            strong: true,
          ),
          const SizedBox(height: AppSpacing.sm),
          _Line(
            label: 'Montant',
            value: guichetMoney(unitAmount, currency),
            colors: colors,
          ),
          if (actions case final Widget actions) ...<Widget>[
            const SizedBox(height: AppSpacing.md),
            Divider(height: 1, color: colors.line),
            const SizedBox(height: AppSpacing.md),
            actions,
          ],
        ],
      ),
    );
  }
}

class _PendingTickets extends StatelessWidget {
  const _PendingTickets({
    required this.loading,
    required this.errorMessage,
    required this.onRetry,
    required this.colors,
  });

  final bool loading;
  final String? errorMessage;
  final VoidCallback onRetry;
  final KoraColors colors;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      variant: KoraCardVariant.mist,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          if (errorMessage != null) GuichetErrorNote(message: errorMessage!),
          if (loading)
            const Center(child: KoraLoadingIndicator())
          else
            Text(
              'Le paiement est confirmé. Les billets apparaissent ici dès '
              'que le serveur les a émis.',
              textAlign: TextAlign.center,
              style: AppTextStyles.body(colors.textMuted),
            ),
          const SizedBox(height: AppSpacing.md),
          KoraButton(
            label: 'Actualiser les billets',
            variant: KoraButtonVariant.secondary,
            onPressed: loading ? null : onRetry,
          ),
        ],
      ),
    );
  }
}

class _Line extends StatelessWidget {
  const _Line({
    required this.label,
    required this.value,
    required this.colors,
    this.strong = false,
  });

  final String label;
  final String value;
  final KoraColors colors;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    return Row(
      mainAxisAlignment: MainAxisAlignment.spaceBetween,
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(label, style: AppTextStyles.body(colors.textMuted)),
        const SizedBox(width: AppSpacing.sm),
        Flexible(
          child: Text(
            value,
            textAlign: TextAlign.right,
            style: AppTextStyles.body(
              strong ? AppColors.kora : colors.textPrimary,
            ).copyWith(fontWeight: strong ? FontWeight.w800 : FontWeight.w700),
          ),
        ),
      ],
    );
  }
}

/// « 10 déc. 2026 · 13:00 ».
String guichetDateTime(DateTime d) {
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

  return '${d.day} ${months[d.month - 1]} ${d.year} · $hh:$mm';
}
