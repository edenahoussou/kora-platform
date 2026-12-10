import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/widgets/app_state_placeholder.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../../ops/domain/entities/depart.dart';
import '../cubit/onboard_sale_cubit.dart';
import '../widgets/vente_billet_view.dart';
import '../widgets/vente_encaissement_view.dart';
import '../widgets/vente_progress.dart';
import '../widgets/vente_segment_view.dart';
import '../widgets/vente_siege_view.dart';
import '../widgets/vente_tarif_view.dart';
import '../widgets/vente_voyageur_view.dart';

/// Vendre un billet à bord, pendant le trajet.
///
/// **Une seule page, plusieurs étapes** — et non six routes empilées.
/// Une vente en cours tient un siège retenu et, passé l'encaissement, de
/// l'argent reçu : un retour arrière machinal du convoyeur ne doit pas
/// pouvoir la faire disparaître. Garder l'état dans un seul écran, dont
/// la sortie est explicite, est ce qui protège le mieux ce qui est déjà
/// engagé côté serveur.
class VenteBordPage extends StatefulWidget {
  const VenteBordPage({required this.depart, super.key});

  final Depart depart;

  @override
  State<VenteBordPage> createState() => _VenteBordPageState();
}

class _VenteBordPageState extends State<VenteBordPage> {
  @override
  void initState() {
    super.initState();
    context.read<OnboardSaleCubit>().open();
  }

  /// Quitter en cours de vente se confirme : au-delà du segment, le
  /// serveur a déjà quelque chose en main.
  Future<bool> _confirmLeave(OnboardSaleState state) async {
    const Set<OnboardSaleStep> engaged = <OnboardSaleStep>{
      OnboardSaleStep.settlement,
    };
    if (!engaged.contains(state.step)) return true;

    final bool? leave = await showDialog<bool>(
      context: context,
      builder: (BuildContext dialogContext) => AlertDialog(
        title: const Text('Quitter la vente ?'),
        content: const Text(
          'La place est retenue et l’encaissement est engagé. '
          'Quitter maintenant ne l’annule pas côté serveur.',
        ),
        actions: <Widget>[
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(false),
            child: const Text('Rester'),
          ),
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(true),
            child: const Text('Quitter'),
          ),
        ],
      ),
    );

    return leave ?? false;
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return BlocBuilder<OnboardSaleCubit, OnboardSaleState>(
      builder: (BuildContext context, OnboardSaleState state) {
        return PopScope(
          canPop: false,
          onPopInvokedWithResult: (bool didPop, Object? result) async {
            if (didPop) return;
            if (await _confirmLeave(state) && context.mounted) {
              Navigator.of(context).pop();
            }
          },
          child: Scaffold(
            appBar: ScreenHeader(
              eyebrow: widget.depart.route,
              title: _titleFor(state.step),
              onBack: () async {
                if (await _confirmLeave(state) && context.mounted) {
                  Navigator.of(context).pop();
                }
              },
            ),
            body: SafeArea(
              child: Padding(
                padding: const EdgeInsets.fromLTRB(
                  AppSpacing.md,
                  0,
                  AppSpacing.md,
                  AppSpacing.md,
                ),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: <Widget>[
                    // Où l'on en est, repris du parcours d'achat voyageur :
                    // une vente se fait debout, souvent interrompue.
                    if (VenteProgress.rankOf(state.step) != null) ...<Widget>[
                      VenteProgress(step: state.step),
                      const SizedBox(height: AppSpacing.md),
                    ],
                    Expanded(child: _body(context, state, koraColors)),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }

  Widget _body(
    BuildContext context,
    OnboardSaleState state,
    KoraColors koraColors,
  ) {
    return switch (state.step) {
      OnboardSaleStep.opening => const Center(
          child: CircularProgressIndicator(
            strokeWidth: 2.4,
            color: AppColors.gold,
          ),
        ),

      // Le serveur refuse la vente : on affiche SA raison, et on ne
      // propose pas de contourner. Un convoyeur doit pouvoir dire au
      // voyageur pourquoi, pas seulement que ça ne marche pas.
      OnboardSaleStep.blocked => AppStatePlaceholder.error(
          message: state.blockedReason ??
              'La vente à bord n’est pas ouverte sur ce départ.',
          actionLabel: 'Réessayer',
          onAction: () => context.read<OnboardSaleCubit>().open(),
        ),

      OnboardSaleStep.segment => const VenteSegmentView(),
      OnboardSaleStep.seat => const VenteSiegeView(),
      OnboardSaleStep.traveller => VenteVoyageurView(depart: widget.depart),
      OnboardSaleStep.fare => const VenteTarifView(),
      OnboardSaleStep.settlement => const VenteEncaissementView(),
      OnboardSaleStep.issued => VenteBilletView(depart: widget.depart),
    };
  }

  String _titleFor(OnboardSaleStep step) => switch (step) {
        OnboardSaleStep.opening || OnboardSaleStep.blocked => 'Vendre un billet',
        OnboardSaleStep.segment => 'Montée et descente',
        OnboardSaleStep.seat => 'Choisir la place',
        OnboardSaleStep.traveller => 'Le voyageur',
        OnboardSaleStep.fare => 'Tarif',
        OnboardSaleStep.settlement => 'Encaissement',
        OnboardSaleStep.issued => 'Billet émis',
      };
}

/// Bandeau d'erreur commun aux étapes — le message du serveur, tel quel.
class VenteErrorNote extends StatelessWidget {
  const VenteErrorNote({required this.message, super.key});

  final String message;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Container(
      width: double.infinity,
      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
      padding: const EdgeInsets.all(AppSpacing.sm),
      decoration: BoxDecoration(
        // Un filet, pas un aplat : le message du serveur doit alerter
        // sans écraser l'écran — il s'affiche aussi pour des refus
        // ordinaires (place déjà prise, tarif périmé).
        color: AppColors.danger.withValues(alpha: 0.10),
        borderRadius: BorderRadius.circular(AppRadius.md),
        border: Border.all(color: AppColors.danger.withValues(alpha: 0.45)),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: <Widget>[
          const Icon(
            Icons.error_outline_rounded,
            size: 16,
            color: AppColors.danger,
          ),
          const SizedBox(width: AppSpacing.xs),
          Expanded(
            child: Text(
              message,
              style: AppTextStyles.caption(koraColors.textPrimary),
            ),
          ),
        ],
      ),
    );
  }
}
