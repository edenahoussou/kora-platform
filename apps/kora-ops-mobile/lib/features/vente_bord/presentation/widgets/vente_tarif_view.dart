import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/widgets/kora_button.dart';
import '../../domain/entities/onboard_fare.dart';
import '../../domain/entities/onboard_sale.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../pages/vente_bord_page.dart';
import 'vente_montant.dart';
import 'vente_montant_card.dart';
import 'vente_section_title.dart';

/// Quatrième étape : le prix, avant d'engager quoi que ce soit.
///
/// Le montant affiché vient du serveur et de lui seul. Le terminal ne
/// calcule jamais un tarif : un prix calculé à bord qui divergerait du
/// prix guichet rendrait la recette impossible à rapprocher.
class VenteTarifView extends StatelessWidget {
  const VenteTarifView({super.key});

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;
    final OnboardFare? fare = state.fare;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          VenteErrorNote(message: state.errorMessage!),
        Expanded(
          child: state.busy == OnboardSaleBusy.loading && fare == null
              ? const Center(child: CircularProgressIndicator(strokeWidth: 2.4))
              : fare == null
                  ? Center(
                      child: KoraButton(
                        label: 'Redemander le tarif',
                        variant: KoraButtonVariant.secondary,
                        onPressed: () {
                          if (state.travellers.isNotEmpty) {
                            cubit.submitTravellers(state.travellers);
                          }
                        },
                      ),
                    )
                  : ListView(
                      padding: const EdgeInsets.only(bottom: AppSpacing.md),
                      children: <Widget>[
                        VenteMontantCard(
                          label: state.seatCount > 1
                              ? 'À encaisser (${state.seatCount} places)'
                              : 'À encaisser',
                          amount: formatMontant(
                            fare.amount * state.seatCount,
                            fare.currency,
                          ),
                        ),
                        const SizedBox(height: AppSpacing.md),
                        const VenteSectionTitle(label: 'Le détail'),
                        _Line(
                          icon: Icons.route_rounded,
                          label: 'Trajet',
                          value: '${state.origin?.name ?? '—'} → '
                              '${state.destination?.name ?? '—'}',
                        ),
                        _Line(
                          icon: Icons.event_seat_rounded,
                          label: state.seatCount > 1 ? 'Places' : 'Place',
                          value: state.selectedSeatCodes.isEmpty
                              ? '—'
                              : state.selectedSeatCodes.join(', '),
                        ),
                        _Line(
                          icon: Icons.person_rounded,
                          label: state.seatCount > 1 ? 'Voyageurs' : 'Voyageur',
                          value: state.travellers.isEmpty
                              ? '—'
                              : state.travellers
                                  .map((OnboardTraveller t) => t.fullName)
                                  .join(', '),
                        ),
                        if (state.seatCount == 1)
                          _Line(
                            icon: Icons.phone_rounded,
                            label: 'Téléphone',
                            value: state.travellers.isEmpty
                                ? '—'
                                : state.travellers.first.phone,
                          ),
                        const SizedBox(height: AppSpacing.md),
                        Row(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: <Widget>[
                            Icon(
                              Icons.info_outline_rounded,
                              size: 15,
                              color: koraColors.textMuted,
                            ),
                            const SizedBox(width: AppSpacing.xs),
                            Expanded(
                              child: Text(
                                'Retenir la place ne l’encaisse pas encore : '
                                'le paiement se confirme à l’étape suivante.',
                                style:
                                    AppTextStyles.caption(koraColors.textMuted),
                              ),
                            ),
                          ],
                        ),
                      ],
                    ),
        ),
        Row(
          children: <Widget>[
            Expanded(
              child: KoraButton(
                label: 'Retour',
                variant: KoraButtonVariant.ghost,
                onPressed: state.isBusy ? null : cubit.back,
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              flex: 2,
              child: KoraButton(
                label: 'Retenir la place',
                isLoading: state.busy == OnboardSaleBusy.holding,
                onPressed: fare == null || state.isBusy ? null : cubit.holdSeat,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// Une ligne du détail : icône, intitulé, valeur alignée à droite.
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
            child: Text(
              label,
              style: AppTextStyles.body(koraColors.textMuted),
            ),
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
