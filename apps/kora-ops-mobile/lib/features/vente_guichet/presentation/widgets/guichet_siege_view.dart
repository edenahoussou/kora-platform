import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../domain/entities/sale_seat.dart';
import '../cubit/guichet_sale_cubit.dart';
import 'guichet_error_note.dart';

/// Troisième étape : la place, avec le **plan de bus complet** du passager
/// (`SeatMap` partagé) — tout le bus visible, sièges libres sur fond blanc,
/// légende des statuts en haut. Supporte la **vente de groupe** : on choisit
/// autant de sièges que de places demandées.
class GuichetSiegeView extends StatelessWidget {
  const GuichetSiegeView({super.key});

  KoraSeat _toKoraSeat(SaleSeat seat, {required bool selected}) {
    final KoraSeatStatus status = selected
        ? KoraSeatStatus.selected
        : seat.available
        ? KoraSeatStatus.available
        : KoraSeatStatus.paid;
    return KoraSeat(label: seat.code, status: status);
  }

  @override
  Widget build(BuildContext context) {
    final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
    final GuichetSaleState state = context.watch<GuichetSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;

    final bool loading = state.busy == GuichetSaleBusy.loadingSeats;
    final int chosen = state.legSelectedSeatCodes.length;
    // Sur l'aller d'un aller-retour, on continue vers le départ retour.
    final bool nextIsReturn = state.isRoundTrip && !state.onReturn;

    final List<KoraSeat> seats = <KoraSeat>[
      for (final SaleSeat seat in state.legSeats)
        _toKoraSeat(
          seat,
          selected: state.legSelectedSeatCodes.contains(seat.code),
        ),
    ];

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          GuichetErrorNote(message: state.errorMessage!),
        Text(
          loading
              ? 'Lecture du plan…'
              : state.isRoundTrip
              ? '${state.onReturn ? 'Retour' : 'Aller'} : '
                    'choisissez $chosen/${state.seatCount} place(s)'
              : 'Choisissez $chosen/${state.seatCount} place(s)',
          style: AppTextStyles.body(
            koraColors.textPrimary,
          ).copyWith(fontWeight: FontWeight.w800),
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
                      'Aucune place disponible sur ce départ.',
                      textAlign: TextAlign.center,
                      style: AppTextStyles.body(koraColors.textMuted),
                    ),
                  ),
                )
              : SingleChildScrollView(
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
                label: nextIsReturn ? 'Choisir le retour' : 'Continuer',
                onPressed: state.legHasAllSeats ? cubit.toTraveller : null,
              ),
            ),
          ],
        ),
      ],
    );
  }
}
