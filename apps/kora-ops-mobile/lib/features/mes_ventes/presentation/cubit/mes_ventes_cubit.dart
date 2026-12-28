import 'dart:async';

import 'package:equatable/equatable.dart';
import 'package:flutter_bloc/flutter_bloc.dart';

import '../../data/mes_ventes_repository.dart';
import '../../domain/entities/counter_sale.dart';

/// Les onglets de « Mes ventes », comme « Mes voyages » côté passager.
enum MesVentesFilter {
  all('Toutes'),
  paid('Payées'),
  cancelled('Annulées');

  const MesVentesFilter(this.label);

  final String label;

  bool accepts(CounterSale sale) => switch (this) {
    all => true,
    paid => sale.status.isCollected,
    cancelled =>
      sale.status == CounterSaleStatus.cancelled ||
          sale.status == CounterSaleStatus.expired,
  };
}

class MesVentesState extends Equatable {
  const MesVentesState({
    this.sales = const <CounterSale>[],
    this.today = const CounterSalesSummary(),
    this.filter = MesVentesFilter.all,
    this.refreshing = false,
    this.offline = false,
    this.query = '',
  });

  final List<CounterSale> sales;

  /// Bilan du jour (ventes payées, montant encaissé).
  final CounterSalesSummary today;
  final MesVentesFilter filter;

  /// Les statuts se relisent sur le serveur.
  final bool refreshing;

  /// La dernière relecture n'a rien obtenu du serveur : les statuts
  /// affichés sont les derniers connus.
  final bool offline;

  /// Recherche saisie : nom ou prénom d'un voyageur, référence de la
  /// vente ou code d'un billet.
  final String query;

  List<CounterSale> get visible => sales
      .where((CounterSale s) => filter.accepts(s) && s.matches(query))
      .toList(growable: false);

  int countFor(MesVentesFilter value) => sales
      .where((CounterSale s) => value.accepts(s) && s.matches(query))
      .length;

  MesVentesState copyWith({
    List<CounterSale>? sales,
    CounterSalesSummary? today,
    MesVentesFilter? filter,
    bool? refreshing,
    bool? offline,
    String? query,
  }) => MesVentesState(
    sales: sales ?? this.sales,
    today: today ?? this.today,
    filter: filter ?? this.filter,
    refreshing: refreshing ?? this.refreshing,
    offline: offline ?? this.offline,
    query: query ?? this.query,
  );

  @override
  List<Object?> get props => <Object?>[
    sales,
    today,
    filter,
    refreshing,
    offline,
    query,
  ];
}

/// « Mes ventes » : le journal de l'agent, aussitôt affiché, puis les
/// statuts relus sur le serveur.
class MesVentesCubit extends Cubit<MesVentesState> {
  MesVentesCubit(this._repository) : super(const MesVentesState()) {
    _changes = _repository.changes.listen((_) => _read());
  }

  final MesVentesRepository _repository;
  late final StreamSubscription<void> _changes;

  Future<void> load() async {
    _read();
    if (state.refreshing) return;
    emit(state.copyWith(refreshing: true));

    final bool reached = await _repository.refreshStatuses();
    if (isClosed) return;
    _read();
    emit(state.copyWith(refreshing: false, offline: !reached));
  }

  void select(MesVentesFilter filter) => emit(state.copyWith(filter: filter));

  void search(String query) => emit(state.copyWith(query: query));

  void _read() {
    if (isClosed) return;
    emit(
      state.copyWith(
        // Les ventes « en attente de paiement » ne sont pas montrées : on ne
        // peut pas poursuivre l'encaissement depuis le journal, seules les
        // ventes encaissées (ou annulées/expirées) restent affichées.
        sales: _repository
            .sales()
            .where(
              (CounterSale s) =>
                  s.status != CounterSaleStatus.awaitingPayment,
            )
            .toList(growable: false),
        today: _repository.today(),
      ),
    );
  }

  @override
  Future<void> close() async {
    await _changes.cancel();
    return super.close();
  }
}
