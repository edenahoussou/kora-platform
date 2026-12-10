import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../../../app/theme/app_spacing.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../cubit/guichet_sale_cubit.dart';
import '../widgets/guichet_billet_view.dart';
import '../widgets/guichet_departs_view.dart';
import '../widgets/guichet_detail_view.dart';
import '../widgets/guichet_progress.dart';
import '../widgets/guichet_siege_view.dart';
import '../widgets/guichet_tarif_view.dart';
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
/// **Une seule page, plusieurs étapes**, comme la vente à bord : on garde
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
        return Scaffold(
          appBar: ScreenHeader(
            eyebrow: 'Vente guichet',
            title: _titleFor(state.step),
            onBack: () {
              // Sur les étapes amont, le bouton retour recule d'une étape
              // plutôt que de quitter d'un coup le parcours.
              final GuichetSaleCubit cubit = context.read<GuichetSaleCubit>();
              if (state.step == GuichetSaleStep.departures) {
                Navigator.of(context).pop();
              } else {
                cubit.back();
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
        );
      },
    );
  }

  Widget _body(GuichetSaleState state) {
    return switch (state.step) {
      GuichetSaleStep.departures => const GuichetDepartsView(),
      GuichetSaleStep.detail => const GuichetDetailView(),
      GuichetSaleStep.seat => const GuichetSiegeView(),
      GuichetSaleStep.traveller => const GuichetVoyageursView(),
      // Tarif + encaissement partagent la même vue : elle gère l'état
      // occupé pendant que le serveur conclut réservation ou vente.
      GuichetSaleStep.fare => const GuichetTarifView(),
      GuichetSaleStep.settlement => const GuichetTarifView(),
      GuichetSaleStep.issued => const GuichetBilletView(),
    };
  }

  String _titleFor(GuichetSaleStep step) => switch (step) {
        GuichetSaleStep.departures => 'Choisir le départ',
        GuichetSaleStep.detail => 'Le voyage',
        GuichetSaleStep.seat => 'Choisir la place',
        GuichetSaleStep.traveller => 'Le voyageur',
        GuichetSaleStep.fare => 'Tarif',
        GuichetSaleStep.settlement => 'Encaissement',
        GuichetSaleStep.issued => 'Billet émis',
      };
}
