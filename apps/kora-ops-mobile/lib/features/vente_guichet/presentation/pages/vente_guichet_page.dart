import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_spacing.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../cubit/guichet_sale_cubit.dart';
import '../widgets/guichet_billet_view.dart';
import '../widgets/guichet_departs_view.dart';
import '../widgets/guichet_paiement_view.dart';
import '../widgets/guichet_progress.dart';
import '../widgets/guichet_siege_view.dart';
import '../widgets/guichet_voyageurs_view.dart';

/// Ce que l'accueil transmet au parcours guichet : le trajet déjà composé
/// (villes + date) et le nombre de voyageurs. Le compositeur vit sur la
/// card d'accueil ; la page guichet démarre donc à la liste des départs.
class GuichetSaleArgs {
  const GuichetSaleArgs({required this.criteria, required this.seatCount});

  final GuichetSearchCriteria criteria;
  final int seatCount;
}

/// Vente guichet : le convoyeur agit comme un agent au comptoir et compose
/// n'importe quel trajet, comme sur l'app passager.
///
/// **Une seule page, plusieurs étapes** : on garde
/// l'état du parcours dans un écran dont la sortie est explicite.
class VenteGuichetPage extends StatefulWidget {
  const VenteGuichetPage({super.key});

  @override
  State<VenteGuichetPage> createState() => _VenteGuichetPageState();
}

class _VenteGuichetPageState extends State<VenteGuichetPage> {
  @override
  void initState() {
    super.initState();
    context.read<GuichetSaleCubit>().open();
  }

  @override
  Widget build(BuildContext context) {
    return BlocBuilder<GuichetSaleCubit, GuichetSaleState>(
      builder: (BuildContext context, GuichetSaleState state) {
        // Le retour système (bouton Android, geste) fait comme la flèche
        // de l'en-tête : il recule d'une étape au lieu de quitter la vente
        // et de perdre la saisie. On ne quitte d'un coup que depuis la
        // liste des départs de l'aller ou une fois les billets émis.
        final bool leaves =
            (state.step == GuichetSaleStep.departures && !state.onReturn) ||
            state.step == GuichetSaleStep.issued;

        return PopScope(
          canPop: leaves,
          onPopInvokedWithResult: (bool didPop, Object? result) {
            if (didPop) return;
            context.read<GuichetSaleCubit>().back();
          },
          child: Scaffold(
            appBar: ScreenHeader(
              eyebrow: 'Vente guichet',
              title: _titleFor(state),
              onBack: () {
                if (leaves) {
                  Navigator.of(context).pop();
                } else {
                  context.read<GuichetSaleCubit>().back();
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
                    if (GuichetProgress.rankOf(state.step) != null) ...<Widget>[
                      GuichetProgress(step: state.step),
                      const SizedBox(height: AppSpacing.md),
                    ],
                    Expanded(child: _body(state)),
                  ],
                ),
              ),
            ),
          ),
        );
      },
    );
  }

  Widget _body(GuichetSaleState state) {
    return switch (state.step) {
      GuichetSaleStep.departures => const GuichetDepartsView(),
      GuichetSaleStep.seat => const GuichetSiegeView(),
      GuichetSaleStep.traveller => const GuichetVoyageursView(),
      GuichetSaleStep.settlement => const GuichetPaiementView(),
      GuichetSaleStep.issued => const GuichetBilletView(),
    };
  }

  String _titleFor(GuichetSaleState state) => switch (state.step) {
    GuichetSaleStep.departures when state.onReturn => 'Choisir le retour',
    GuichetSaleStep.departures when state.isRoundTrip => 'Choisir l’aller',
    GuichetSaleStep.departures => 'Choisir le départ',
    GuichetSaleStep.seat when state.onReturn => 'Place au retour',
    GuichetSaleStep.seat when state.isRoundTrip => 'Place à l’aller',
    GuichetSaleStep.seat => 'Choisir la place',
    GuichetSaleStep.traveller => 'Informations voyageurs',
    GuichetSaleStep.settlement => 'Paiement',
    GuichetSaleStep.issued => 'Billets',
  };
}
