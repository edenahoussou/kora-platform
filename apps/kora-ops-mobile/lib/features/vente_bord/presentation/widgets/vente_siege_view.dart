import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/onboard_seat.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../pages/vente_bord_page.dart';
import 'vente_trajet_rappel.dart';

/// Deuxième étape : la place, avec le **plan de bus complet** du passager.
///
/// On réutilise le `SeatMap` partagé (écran « Choisissez votre siège ») :
/// tout le bus est visible, les sièges libres ressortent, et la **légende
/// des statuts** est posée en haut. C'est exactement ce que voit le
/// voyageur sur l'app passager.
///
/// Le statut de chaque siège vient du serveur : libre (vendable sur ce
/// tronçon) ou déjà vendu. Le terminal ne décide jamais seul qu'une place
/// est libre.
class VenteSiegeView extends StatelessWidget {
  const VenteSiegeView({super.key});

  /// Traduit un siège de la vente en siège d'affichage du design-system.
  ///
  /// - choisi par le convoyeur → `selected` (doré, désélectionnable) ;
  /// - vendable sur le tronçon → `available` (libre) ;
  /// - sinon → `paid` (déjà vendu), non sélectionnable.
  KoraSeat _toKoraSeat(OnboardSeat seat, {required bool selected}) {
    final KoraSeatStatus status = selected
        ? KoraSeatStatus.selected
        : seat.available
            ? KoraSeatStatus.available
            : KoraSeatStatus.paid;
    return KoraSeat(label: seat.code, status: status);
  }

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;

    final bool loading = state.busy == OnboardSaleBusy.loading;
    final int libres =
        state.seats.where((OnboardSeat s) => s.available).length;

    final List<KoraSeat> seats = <KoraSeat>[
      for (final OnboardSeat seat in state.seats)
        _toKoraSeat(seat, selected: state.selectedSeatCodes.contains(seat.code)),
    ];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          VenteErrorNote(message: state.errorMessage!),
        VenteTrajetRappel(
          origin: state.origin?.name,
          destination: state.destination?.name,
        ),
        const SizedBox(height: AppSpacing.sm),
        Text(
          loading
              ? 'Lecture du plan…'
              : '${state.selectedSeatCodes.length} / ${state.seatCount} '
                  'place(s) choisie(s) · $libres vendable(s) sur ce tronçon',
          style: AppTextStyles.caption(koraColors.textMuted),
        ),
        const SizedBox(height: AppSpacing.sm),
        Expanded(
          child: loading
              ? const Center(child: KoraLoadingIndicator())
              : seats.isEmpty
                  ? Center(
                      child: Padding(
                        padding: const EdgeInsets.all(AppSpacing.lg),
                        child: Text(
                          'Aucune place vendable entre ces deux arrêts.',
                          textAlign: TextAlign.center,
                          style: AppTextStyles.body(koraColors.textMuted),
                        ),
                      ),
                    )
                  : SingleChildScrollView(
                      // Le plan sur fond clair, comme l'écran passager.
                      child: Container(
                        padding: const EdgeInsets.symmetric(
                          vertical: AppSpacing.md,
                        ),
                        decoration: BoxDecoration(
                          color: AppColors.white,
                          borderRadius: BorderRadius.circular(AppRadius.lg),
                          border: Border.all(color: koraColors.line),
                        ),
                        child: SeatMap(
                          seats: seats,
                          legendStatuses: const <KoraSeatStatus>{
                            KoraSeatStatus.available,
                            KoraSeatStatus.selected,
                            KoraSeatStatus.paid,
                          },
                          onSeatTap: (KoraSeat tapped) {
                            // Seuls un siège libre ou un siège déjà choisi
                            // réagissent ; un siège vendu ne fait rien.
                            if (tapped.status == KoraSeatStatus.available ||
                                tapped.status == KoraSeatStatus.selected) {
                              cubit.toggleSeat(tapped.label);
                            }
                          },
                        ),
                      ),
                    ),
        ),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: <Widget>[
            Expanded(
              child: KoraButton(
                label: 'Retour',
                variant: KoraButtonVariant.ghost,
                onPressed: cubit.back,
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              flex: 2,
              child: KoraButton(
                label: 'Continuer',
                onPressed: state.hasAllSeats ? cubit.goToTraveller : null,
              ),
            ),
          ],
        ),
      ],
    );
  }
}
