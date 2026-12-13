import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/widgets/app_text_field.dart';
import '../../../../core/widgets/kora_button.dart';
import '../../domain/entities/onboard_fare.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../pages/vente_bord_page.dart';
import 'vente_choix_tile.dart';
import 'vente_montant.dart';
import 'vente_montant_card.dart';
import 'vente_section_title.dart';

/// Cinquième étape : encaisser.
///
/// **Les modes viennent du serveur**, jamais d'une liste écrite ici. Le
/// mode retenu pour la vente à bord est une décision qui se prend côté
/// backend : le jour où il publie le paiement en espèces, cet écran le
/// propose sans qu'une ligne change. Une liste vide est un refus parlant,
/// pas un écran cassé.
///
/// Et rien n'est annoncé confirmé avant que le serveur le dise : tant
/// qu'il répond « en attente », cet écran attend, visiblement.
class VenteEncaissementView extends StatefulWidget {
  const VenteEncaissementView({super.key});

  @override
  State<VenteEncaissementView> createState() => _VenteEncaissementViewState();
}

class _VenteEncaissementViewState extends State<VenteEncaissementView> {
  OnboardPaymentOption? _chosen;
  final TextEditingController _phone = TextEditingController();
  final TextEditingController _network = TextEditingController();
  final TextEditingController _reference = TextEditingController();

  @override
  void dispose() {
    _phone.dispose();
    _network.dispose();
    _reference.dispose();
    super.dispose();
  }

  /// L'icône dit le geste attendu : tendre la main, ou attendre une
  /// validation sur le téléphone du voyageur.
  IconData _iconOf(OnboardPaymentOption option) {
    if (option.needsNetwork || option.needsPhone) {
      return Icons.smartphone_rounded;
    }

    return Icons.payments_rounded;
  }

  void _settle(OnboardSaleState state) {
    final OnboardPaymentOption? option = _chosen;
    if (option == null) return;

    final int? total = state.fare?.totalFor(state.seatCount);

    context.read<OnboardSaleCubit>().settle(
      option: option,
      amountReceived: total,
      payerPhone: option.needsPhone
          ? (_phone.text.trim().isEmpty
                ? (state.travellers.isEmpty
                      ? null
                      : state.travellers.first.phone)
                : _phone.text.trim())
          : null,
      mobileMoneyNetwork: option.needsNetwork && _network.text.trim().isNotEmpty
          ? _network.text.trim()
          : null,
      providerReference:
          option.needsReference && _reference.text.trim().isNotEmpty
          ? _reference.text.trim()
          : null,
    );
  }

  @override
  Widget build(BuildContext context) {
    final OnboardSaleCubit cubit = context.read<OnboardSaleCubit>();
    final OnboardSaleState state = context.watch<OnboardSaleCubit>().state;
    final KoraColors koraColors = context.koraColors;
    final bool waiting = state.settlement?.isPending ?? false;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (state.errorMessage != null)
          VenteErrorNote(message: state.errorMessage!),
        Expanded(
          child: ListView(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            children: <Widget>[
              VenteMontantCard(
                label: state.seatCount > 1
                    ? 'À encaisser (${state.seatCount} places)'
                    : 'À encaisser',
                amount: state.fare == null
                    ? '—'
                    : formatMontant(
                        state.fare!.totalFor(state.seatCount),
                        state.fare!.currency,
                      ),
                footnote:
                    '${state.seatCount > 1 ? 'Places' : 'Place'} '
                    '${state.selectedSeatCodes.isEmpty ? '—' : state.selectedSeatCodes.join(', ')} '
                    'retenue(s) · ${state.origin?.name ?? '—'} → '
                    '${state.destination?.name ?? '—'}',
              ),
              const SizedBox(height: AppSpacing.md),

              if (waiting) ...<Widget>[
                _Waiting(message: state.settlement?.message),
              ] else ...<Widget>[
                const VenteSectionTitle(
                  label: 'Encaissement',
                  hint: 'Ce que le serveur accepte ici',
                ),
                if (state.busy == OnboardSaleBusy.loading &&
                    state.paymentOptions.isEmpty)
                  const Center(
                    child: Padding(
                      padding: EdgeInsets.all(AppSpacing.md),
                      child: CircularProgressIndicator(
                        strokeWidth: 2.4,
                        color: AppColors.gold,
                      ),
                    ),
                  )
                else if (state.paymentOptions.isEmpty)
                  Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      Text(
                        'Le serveur n’accepte aucun mode d’encaissement '
                        'pour cette vente.',
                        style: AppTextStyles.body(koraColors.textPrimary),
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      KoraButton(
                        label: 'Réessayer',
                        variant: KoraButtonVariant.secondary,
                        onPressed: cubit.loadPaymentOptions,
                      ),
                    ],
                  )
                else
                  for (final OnboardPaymentOption option
                      in state.paymentOptions)
                    VenteChoixTile(
                      title: option.label,
                      subtitle: option.needsPhone || option.needsNetwork
                          ? 'À valider sur le téléphone du payeur'
                          : 'Encaissé de la main à la main',
                      icon: _iconOf(option),
                      selected: _chosen == option,
                      onTap: () => setState(() => _chosen = option),
                    ),

                if (_chosen?.needsPhone ?? false) ...<Widget>[
                  const SizedBox(height: AppSpacing.sm),
                  AppTextField(
                    label: 'Téléphone du payeur',
                    controller: _phone,
                    keyboardType: TextInputType.phone,
                  ),
                  const SizedBox(height: AppSpacing.xs),
                  Text(
                    'Laissé vide, le numéro du voyageur est utilisé.',
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ],
                if (_chosen?.needsReference ?? false) ...<Widget>[
                  const SizedBox(height: AppSpacing.sm),
                  AppTextField(
                    label: 'Référence de la transaction',
                    controller: _reference,
                  ),
                  const SizedBox(height: AppSpacing.xs),
                  Text(
                    'Lue sur le SMS de confirmation reçu par le payeur.',
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ],
                if (_chosen?.needsNetwork ?? false) ...<Widget>[
                  const SizedBox(height: AppSpacing.sm),
                  AppTextField(
                    label: 'Réseau mobile money',
                    controller: _network,
                  ),
                ],
              ],
            ],
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        if (waiting)
          KoraButton(
            label: 'Vérifier maintenant',
            icon: Icons.refresh_rounded,
            variant: KoraButtonVariant.secondary,
            isLoading: state.busy == OnboardSaleBusy.settling,
            onPressed: state.isBusy ? null : cubit.retrySettlement,
          )
        else
          KoraButton(
            label: 'Encaisser',
            icon: Icons.lock_outline_rounded,
            isLoading: state.busy == OnboardSaleBusy.settling,
            onPressed: _chosen == null || state.isBusy
                ? null
                : () => _settle(state),
          ),
      ],
    );
  }
}

/// L'attente se dit. Elle ne se déguise jamais en succès.
///
/// Le voyant est **doré en clair comme en sombre** : laissé à la couleur
/// primaire du thème, il se fondait dans le fond navy et l'écran semblait
/// figé — exactement l'instant où le convoyeur a besoin de voir que
/// quelque chose tourne encore.
class _Waiting extends StatelessWidget {
  const _Waiting({this.message});

  final String? message;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      children: <Widget>[
        const SizedBox(height: AppSpacing.lg),
        Container(
          width: 58,
          height: 58,
          alignment: Alignment.center,
          decoration: BoxDecoration(
            shape: BoxShape.circle,
            color: AppColors.gold.withValues(alpha: 0.12),
          ),
          child: const SizedBox(
            width: 28,
            height: 28,
            child: CircularProgressIndicator(
              strokeWidth: 2.6,
              color: AppColors.gold,
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.md),
        Text(
          'Encaissement en attente de confirmation',
          textAlign: TextAlign.center,
          style: AppTextStyles.titleMedium(koraColors.textPrimary),
        ),
        const SizedBox(height: AppSpacing.xs),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: AppSpacing.sm),
          child: Text(
            message ??
                'Le billet ne sera émis que lorsque le serveur aura confirmé '
                    'le paiement. N’encaissez pas une seconde fois.',
            textAlign: TextAlign.center,
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
        ),
      ],
    );
  }
}
