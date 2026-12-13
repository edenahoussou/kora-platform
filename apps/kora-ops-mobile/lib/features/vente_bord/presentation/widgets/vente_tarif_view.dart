import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../../core/widgets/sale_summary.dart';
import '../../../ops/domain/entities/depart.dart';
import '../../domain/entities/onboard_fare.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../pages/vente_bord_page.dart' show VenteErrorNote;
import 'vente_montant.dart';

/// Quatrième étape : le **récapitulatif**, sur le modèle de l'écran
/// « Récapitulatif » de l'app passager — la carte bleu nuit du voyage,
/// les voyageurs et leur siège, puis le détail du prix jusqu'au total.
///
/// Le montant vient du serveur et de lui seul. Le terminal ne calcule
/// jamais un tarif : un prix calculé à bord qui divergerait du prix
/// guichet rendrait la recette impossible à rapprocher.
class VenteTarifView extends StatelessWidget {
  const VenteTarifView({required this.depart, super.key});

  final Depart depart;

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;
    final KoraColors colors = context.koraColors;
    final OnboardFare? fare = state.fare;
    final int count = state.seatCount;
    final List<String> seats = state.selectedSeatCodes.toList();

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          VenteErrorNote(message: state.errorMessage!),
        Expanded(
          child: state.busy == OnboardSaleBusy.loading && fare == null
              ? const Center(child: KoraLoadingIndicator())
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
                    SaleTripCard(
                      tagLabel: 'Vente à bord',
                      seatCodes: seats,
                      origin: state.origin?.name ?? '—',
                      destination: state.destination?.name ?? '—',
                      whenLabel: _whenOf(depart),
                      boardingLabel: state.origin == null
                          ? null
                          : 'Montée à ${state.origin!.name}',
                    ),
                    SaleSectionTitle(
                      title: count > 1 ? 'Voyageurs' : 'Voyageur',
                      actionLabel: 'Modifier',
                      onAction: state.isBusy ? null : cubit.back,
                    ),
                    SalePassengersCard(
                      passengers: <SalePassenger>[
                        for (int i = 0; i < state.travellers.length; i++)
                          SalePassenger(
                            name: state.travellers[i].fullName,
                            phone: state.travellers[i].phone,
                            seatCode:
                                state.travellers[i].seatCode ??
                                (i < seats.length ? seats[i] : ''),
                          ),
                      ],
                    ),
                    const SaleSectionTitle(title: 'Détail du prix'),
                    SalePriceCard(
                      ticketsLabel: count > 1 ? '$count billets' : '1 billet',
                      subtotal: formatMontant(
                        fare.totalFor(count),
                        fare.currency,
                      ),
                      unitPrice: count > 1
                          ? formatMontant(fare.amount, fare.currency)
                          : null,
                      total: formatMontant(fare.totalFor(count), fare.currency),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: <Widget>[
                        Icon(
                          Icons.info_outline_rounded,
                          size: 15,
                          color: colors.textMuted,
                        ),
                        const SizedBox(width: AppSpacing.xs),
                        Expanded(
                          child: Text(
                            'Retenir la place ne l’encaisse pas encore : '
                            'le paiement se confirme à l’étape suivante.',
                            style: AppTextStyles.caption(colors.textMuted),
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

  /// « Jeudi 11 déc. · 14:00 » à partir de la date et de l'heure du
  /// départ ; à défaut, les valeurs telles quelles.
  static String _whenOf(Depart depart) {
    final DateTime? at = _parse(depart.date, depart.heure);

    return at == null ? '${depart.date} · ${depart.heure}' : saleWhenLabel(at);
  }

  /// Le départ arrive en « 11/12/2026 » ou en « 2026-12-11 ».
  static DateTime? _parse(String date, String heure) {
    final RegExpMatch? fr = RegExp(
      r'^(\d{1,2})/(\d{1,2})/(\d{4})$',
    ).firstMatch(date.trim());
    final String iso = fr == null
        ? date.trim()
        : '${fr.group(3)}-${fr.group(2)!.padLeft(2, '0')}-'
              '${fr.group(1)!.padLeft(2, '0')}';

    return DateTime.tryParse('${iso}T${heure.trim()}');
  }
}
