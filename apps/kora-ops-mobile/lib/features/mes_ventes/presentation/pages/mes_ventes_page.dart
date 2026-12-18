import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/config/app_config.dart';
import '../../../../app/router/app_routes.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../core/widgets/main_app_bar.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../../../injection/injection.dart';
import '../../../caisse/presentation/cubit/caisse_cubit.dart';
import '../../domain/entities/counter_sale.dart';
import '../cubit/mes_ventes_cubit.dart';
import '../widgets/mes_ventes_view.dart';
import '../widgets/ticket_actions.dart';

/// « Mes ventes » : les billets vendus au guichet par le convoyeur, leur
/// statut, et en haut l'argent disponible dans ses caisses.
class MesVentesPage extends StatefulWidget {
  const MesVentesPage({super.key, this.asTab = false});

  /// Onglet de la barre du bas (agence) : en-tête d'onglet, sans retour.
  final bool asTab;

  @override
  State<MesVentesPage> createState() => _MesVentesPageState();
}

class _MesVentesPageState extends State<MesVentesPage> {
  CaisseCubit? get _caisse =>
      AppConfig.instance.guichetCaisse ? getIt<CaisseCubit>() : null;

  @override
  void initState() {
    super.initState();
    unawaited(context.read<MesVentesCubit>().load());
    final CaisseCubit? caisse = _caisse;
    if (caisse != null) unawaited(caisse.load());
  }

  Future<void> _refresh() async {
    final CaisseCubit? caisse = _caisse;
    await Future.wait(<Future<void>>[
      context.read<MesVentesCubit>().load(),
      if (caisse != null) caisse.load(),
    ]);
  }

  @override
  Widget build(BuildContext context) {
    final CaisseCubit? caisse = _caisse;

    return Scaffold(
      appBar: widget.asTab
          ? const MainAppBar(eyebrow: 'Vente guichet', title: 'Mes ventes')
          : const ScreenHeader(eyebrow: 'Vente guichet', title: 'Mes ventes'),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            0,
            AppSpacing.md,
            0,
          ),
          child: BlocBuilder<MesVentesCubit, MesVentesState>(
            builder: (BuildContext context, MesVentesState state) {
              Widget view(CaisseState? caisseState) => MesVentesView(
                state: state,
                caisse: caisseState,
                onSelect: context.read<MesVentesCubit>().select,
                onOpenSale: (CounterSale sale) =>
                    context.push(AppRoutes.venteDetail, extra: sale),
                onOpenCaisse: () async {
                  await context.push(AppRoutes.caisse);
                  if (caisse != null) unawaited(caisse.load());
                },
                onRefresh: _refresh,
                onSearch: context.read<MesVentesCubit>().search,
                onAction: (CounterSale sale, TicketAction action) =>
                    unawaited(runSaleAction(context, sale, action)),
              );

              if (caisse == null) return view(null);

              return BlocBuilder<CaisseCubit, CaisseState>(
                bloc: caisse,
                builder: (BuildContext context, CaisseState caisseState) =>
                    view(caisseState),
              );
            },
          ),
        ),
      ),
    );
  }
}
