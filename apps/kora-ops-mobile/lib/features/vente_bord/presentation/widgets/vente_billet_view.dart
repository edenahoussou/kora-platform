import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/errors/failures.dart';
import '../../../../core/result/result.dart';
import '../../../../core/widgets/kora_button.dart';
import '../../../../injection/injection.dart';
import '../../../ops/domain/entities/depart.dart';
import '../../../printing/domain/entities/ticket_payload.dart';
import '../../../printing/domain/usecases/print_ticket.dart';
import '../../domain/entities/onboard_sale.dart';
import '../cubit/onboard_sale_cubit.dart';
import 'vente_montant.dart';
import 'vente_montant_card.dart';
import 'vente_section_title.dart';

/// Dernière étape : le billet, confirmé par le serveur.
///
/// On n'arrive ici que par [OnboardSaleState.isSaleComplete] — paiement
/// confirmé **et** billet reçu. La référence affichée est celle du
/// serveur : le terminal n'en fabrique jamais.
class VenteBilletView extends StatefulWidget {
  const VenteBilletView({required this.depart, super.key});

  final Depart depart;

  @override
  State<VenteBilletView> createState() => _VenteBilletViewState();
}

class _VenteBilletViewState extends State<VenteBilletView> {
  bool _printing = false;
  String? _printMessage;

  Future<void> _print(OnboardTicket ticket) async {
    setState(() {
      _printing = true;
      _printMessage = null;
    });

    final Result<bool> result = await getIt<PrintTicket>()(
      TicketPayload(
        tripRoute: '${ticket.originName} - ${ticket.destinationName}',
        tripDate: widget.depart.date,
        tripTime: widget.depart.heure,
        passengerName: ticket.travellerName,
        seatNumber: ticket.seatCode,
        // Le QR du serveur s'il est là ; à défaut la référence, qui
        // reste contrôlable au scan comme à l'œil.
        qrData: ticket.qrPayload ?? ticket.reference,
      ),
    );
    if (!mounted) return;

    setState(() {
      _printing = false;
      _printMessage = result.when(
        onSuccess: (bool done) =>
            done ? 'Billet imprimé.' : 'L’imprimante n’a pas confirmé.',
        onFailure: (Failure failure) => failure.message,
      );
    });
  }

  Future<void> _printAll(List<OnboardTicket> tickets) async {
    for (final OnboardTicket ticket in tickets) {
      await _print(ticket);
      if (!mounted) return;
    }
  }

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;
    final List<OnboardTicket> tickets = state.tickets;

    if (tickets.isEmpty) {
      return const Center(child: CircularProgressIndicator(strokeWidth: 2.4));
    }

    final int total =
        tickets.fold<int>(0, (int sum, OnboardTicket t) => sum + t.amount);
    final bool multiple = tickets.length > 1;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Expanded(
          child: ListView(
            children: <Widget>[
              VenteMontantCard(
                label: multiple
                    ? 'Vente confirmée (${tickets.length} billets)'
                    : 'Vente confirmée',
                amount: formatMontant(total, tickets.first.currency),
                footnote: multiple
                    ? tickets.map((OnboardTicket t) => t.reference).join(' · ')
                    : tickets.first.reference,
                badge: const _ConfirmeBadge(),
              ),
              const SizedBox(height: AppSpacing.md),
              for (final OnboardTicket ticket in tickets) ...<Widget>[
                VenteSectionTitle(
                  label: multiple
                      ? 'Billet · ${ticket.travellerName}'
                      : 'Le billet',
                ),
                _Line(
                  icon: Icons.route_rounded,
                  label: 'Trajet',
                  value: '${ticket.originName} → ${ticket.destinationName}',
                ),
                _Line(
                  icon: Icons.event_seat_rounded,
                  label: 'Place',
                  value: ticket.seatCode,
                ),
                _Line(
                  icon: Icons.person_rounded,
                  label: 'Voyageur',
                  value: ticket.travellerName,
                ),
                _Line(
                  icon: Icons.confirmation_number_rounded,
                  label: 'Référence',
                  value: ticket.reference,
                ),
                const SizedBox(height: AppSpacing.sm),
              ],
              if (_printMessage != null) ...<Widget>[
                const SizedBox(height: AppSpacing.sm),
                Text(
                  _printMessage!,
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
              ],
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        KoraButton(
          label: multiple ? 'Imprimer les billets' : 'Imprimer le billet',
          icon: Icons.print_outlined,
          variant: KoraButtonVariant.secondary,
          isLoading: _printing,
          onPressed: _printing ? null : () => _printAll(tickets),
        ),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: <Widget>[
            Expanded(
              child: KoraButton(
                label: 'Terminer',
                variant: KoraButtonVariant.ghost,
                onPressed: () => Navigator.of(context).pop(),
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: KoraButton(
                label: 'Vendre un autre',
                // Remet la clé d'idempotence à zéro : c'est une vente
                // réellement nouvelle, pas une reprise de celle-ci.
                onPressed: () {
                  cubit.reset();
                  cubit.open();
                },
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// La pastille dorée de l'en-tête : ce qu'elle affirme vient du serveur.
class _ConfirmeBadge extends StatelessWidget {
  const _ConfirmeBadge();

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
      decoration: BoxDecoration(
        color: AppColors.gold,
        borderRadius: BorderRadius.circular(AppRadius.pill),
      ),
      child: const Row(
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Icon(Icons.check_rounded, size: 13, color: AppColors.kora),
          SizedBox(width: 3),
          Text(
            'Émis',
            style: TextStyle(
              color: AppColors.kora,
              fontSize: 10,
              fontWeight: FontWeight.w800,
            ),
          ),
        ],
      ),
    );
  }
}

class _Line extends StatelessWidget {
  const _Line({
    required this.icon,
    required this.label,
    required this.value,
  });

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 7),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          Icon(icon, size: 16, color: AppColors.gold),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(label, style: AppTextStyles.body(koraColors.textMuted)),
          ),
          Expanded(
            flex: 2,
            child: Text(
              value,
              textAlign: TextAlign.end,
              style: AppTextStyles.body(koraColors.textPrimary),
            ),
          ),
        ],
      ),
    );
  }
}
