import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../caisse/domain/entities/cash_session.dart';
import '../../../caisse/presentation/cubit/caisse_cubit.dart';
import '../../../vente_guichet/presentation/widgets/guichet_paiement_view.dart'
    show guichetMoney;
import '../../domain/entities/counter_sale.dart';
import '../cubit/mes_ventes_cubit.dart';
import 'ticket_actions.dart';
import 'vente_format.dart';

/// Le contenu de « Mes ventes » : en haut ce qui est disponible dans les
/// caisses, puis les ventes par onglet, comme « Mes voyages » côté
/// passager.
class MesVentesView extends StatelessWidget {
  const MesVentesView({
    super.key,
    required this.state,
    required this.caisse,
    required this.onSelect,
    required this.onOpenSale,
    required this.onOpenCaisse,
    required this.onRefresh,
    this.onSearch,
    this.onAction,
  });

  final MesVentesState state;

  /// `null` quand la caisse n'est pas active sur cette version.
  final CaisseState? caisse;
  final ValueChanged<MesVentesFilter> onSelect;
  final ValueChanged<CounterSale> onOpenSale;
  final VoidCallback onOpenCaisse;
  final Future<void> Function() onRefresh;

  /// Recherche par voyageur, référence ou code billet.
  final ValueChanged<String>? onSearch;

  /// Partager, télécharger ou imprimer les billets d'une vente payée.
  final void Function(CounterSale sale, TicketAction action)? onAction;

  @override
  Widget build(BuildContext context) {
    final List<CounterSale> visible = state.visible;

    return RefreshIndicator(
      onRefresh: onRefresh,
      child: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xl),
        children: <Widget>[
          CaisseBalanceCard(
            caisse: caisse,
            today: state.today,
            onOpenCaisse: onOpenCaisse,
          ),
          const SizedBox(height: AppSpacing.md),
          if (onSearch != null) ...<Widget>[
            _SearchField(query: state.query, onChanged: onSearch!),
            const SizedBox(height: AppSpacing.sm),
          ],
          SingleChildScrollView(
            scrollDirection: Axis.horizontal,
            child: Row(
              children: <Widget>[
                for (final MesVentesFilter value
                    in MesVentesFilter.values) ...<Widget>[
                  KoraFilterChip(
                    label: '${value.label} · ${state.countFor(value)}',
                    isSelected: value == state.filter,
                    showIcon: false,
                    onTap: () => onSelect(value),
                  ),
                  const SizedBox(width: AppSpacing.sm),
                ],
              ],
            ),
          ),
          if (state.offline) ...<Widget>[
            const SizedBox(height: AppSpacing.sm),
            const _OfflineNote(),
          ],
          const SizedBox(height: 14),
          if (visible.isEmpty && state.query.trim().isNotEmpty)
            _NoMatch(query: state.query.trim())
          else if (visible.isEmpty)
            _EmptyTab(filter: state.filter)
          else
            for (final CounterSale sale in visible) ...<Widget>[
              VenteCard(
                sale: sale,
                onTap: () => onOpenSale(sale),
                onAction: onAction == null
                    ? null
                    : (TicketAction action) => onAction!(sale, action),
              ),
              const SizedBox(height: 10),
            ],
        ],
      ),
    );
  }
}

/// En haut de « Mes ventes » : l'argent disponible dans les caisses
/// (espèces et Mobile Money attendus), ou, sans caisse active, ce qui a
/// été encaissé aujourd'hui.
class CaisseBalanceCard extends StatelessWidget {
  const CaisseBalanceCard({
    super.key,
    required this.caisse,
    required this.today,
    required this.onOpenCaisse,
  });

  final CaisseState? caisse;
  final CounterSalesSummary today;
  final VoidCallback onOpenCaisse;

  @override
  Widget build(BuildContext context) {
    final CaisseState? caisse = this.caisse;
    final CashSession? session = caisse?.session;
    final bool showCaisse =
        caisse != null && !caisse.unavailable && caisse.loaded;
    final bool open = session != null && session.isOpen;

    final String eyebrow;
    final String amount;
    final String status;
    if (!showCaisse) {
      eyebrow = 'ENCAISSÉ AUJOURD’HUI';
      amount = guichetMoney(today.collected, today.currency);
      status = 'Mobile Money reçu sur le téléphone des payeurs.';
    } else if (session == null) {
      eyebrow = 'DISPONIBLE EN CAISSE';
      amount = guichetMoney(0, today.currency);
      status = caisse.overview == null
          ? (caisse.errorMessage ?? 'Caisse illisible pour le moment.')
          : 'Caisse fermée : ouvrez-la pour encaisser.';
    } else {
      eyebrow = 'DISPONIBLE EN CAISSE';
      amount = guichetMoney(
        session.totalCash + session.totalMobileMoney,
        today.currency,
      );
      status = switch (session) {
        _ when session.isPendingApproval =>
          'Caisse fermée, en attente de validation de l’agence.',
        _ when open && session.openedAt != null =>
          'Caisse ouverte à ${ventesTime(session.openedAt!)}.',
        _ when open => 'Caisse ouverte.',
        _ => 'Caisse fermée.',
      };
    }

    return KoraCard(
      variant: KoraCardVariant.navy,
      onTap: showCaisse ? onOpenCaisse : null,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            children: <Widget>[
              Expanded(
                child: Text(
                  eyebrow,
                  style: AppTextStyles.eyebrow(AppColors.gold),
                ),
              ),
              if (showCaisse)
                KoraTag(
                  label: open ? 'Ouverte' : 'Fermée',
                  variant: KoraTagVariant.gold,
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            amount,
            style: const TextStyle(
              color: AppColors.white,
              fontSize: 28,
              fontWeight: FontWeight.w900,
              letterSpacing: -0.6,
            ),
          ),
          const SizedBox(height: 4),
          Text(
            status,
            style: TextStyle(
              color: AppColors.white.withValues(alpha: 0.65),
              fontSize: 12,
            ),
          ),
          if (showCaisse && session != null) ...<Widget>[
            Container(
              height: 1,
              margin: const EdgeInsets.symmetric(vertical: AppSpacing.md),
              color: AppColors.white.withValues(alpha: 0.12),
            ),
            for (final CashLedger ledger in session.ledgers)
              _BalanceLine(
                label: ledger.label,
                value: guichetMoney(ledger.expectedBalance, today.currency),
              ),
          ],
          Container(
            height: 1,
            margin: const EdgeInsets.symmetric(vertical: AppSpacing.md),
            color: AppColors.white.withValues(alpha: 0.12),
          ),
          Row(
            children: <Widget>[
              Expanded(
                child: Text(
                  today.count == 0
                      ? 'Aucune vente payée aujourd’hui'
                      : '${today.count} vente${today.count > 1 ? 's' : ''} '
                            'payée${today.count > 1 ? 's' : ''} aujourd’hui · '
                            '${guichetMoney(today.collected, today.currency)}',
                  style: TextStyle(
                    color: AppColors.white.withValues(alpha: 0.8),
                    fontSize: 12,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              // Blanc, pas doré : le trait doré de la carte navy passe
              // juste derrière ce coin.
              if (showCaisse) ...<Widget>[
                const Text(
                  'Ma caisse',
                  style: TextStyle(
                    color: AppColors.white,
                    fontSize: 12,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const Icon(
                  Icons.chevron_right_rounded,
                  size: 18,
                  color: AppColors.white,
                ),
              ],
            ],
          ),
        ],
      ),
    );
  }
}

class _BalanceLine extends StatelessWidget {
  const _BalanceLine({required this.label, required this.value});

  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 6),
      child: Row(
        children: <Widget>[
          Expanded(
            child: Text(
              label,
              overflow: TextOverflow.ellipsis,
              style: TextStyle(
                color: AppColors.white.withValues(alpha: 0.65),
                fontSize: 12,
              ),
            ),
          ),
          Text(
            value,
            style: const TextStyle(
              color: AppColors.white,
              fontSize: 13,
              fontWeight: FontWeight.w800,
            ),
          ),
        ],
      ),
    );
  }
}

/// La couleur de statut d'une vente : bleu Kora quand c'est encaissé,
/// jaune Kora en attente, neutre pour ce qui ne compte plus.
KoraTagVariant ventesStatusVariant(CounterSaleStatus status) =>
    switch (status) {
      CounterSaleStatus.paid ||
      CounterSaleStatus.boarded => KoraTagVariant.navy,
      CounterSaleStatus.awaitingPayment => KoraTagVariant.gold,
      CounterSaleStatus.cancelled ||
      CounterSaleStatus.expired => KoraTagVariant.outline,
    };

/// La carte d'une vente : fond blanc et filet fin, statut en couleur
/// Kora, référence, trajet, date et sièges, voyageurs, puis l'heure de
/// vente, le paiement et le montant. Une vente payée porte en pied les
/// actions du guichet : partager, télécharger, imprimer.
class VenteCard extends StatelessWidget {
  const VenteCard({super.key, required this.sale, this.onTap, this.onAction});

  final CounterSale sale;
  final VoidCallback? onTap;

  /// `null` : pas d'actions (vente non payée, ou aperçu).
  final ValueChanged<TicketAction>? onAction;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final String seats = sale.seatCodes.isEmpty
        ? ''
        : ' · ${sale.seatCodes.length > 1 ? 'Sièges' : 'Siège'} '
              '${sale.seatCodes.join(', ')}';
    final bool withActions = onAction != null && sale.status.isCollected;

    return KoraCard(
      onTap: onTap,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisSize: MainAxisSize.min,
        children: <Widget>[
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              KoraTag(
                label: ventesStatusLabel(sale.status),
                variant: ventesStatusVariant(sale.status),
              ),
              const SizedBox(width: AppSpacing.sm),
              Flexible(
                child: Text(
                  sale.reference,
                  overflow: TextOverflow.ellipsis,
                  style: AppTextStyles.caption(
                    colors.textMuted,
                  ).copyWith(fontWeight: FontWeight.w700),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Text(
            sale.lineLabel,
            style: TextStyle(
              color: colors.textPrimary,
              fontSize: 18,
              fontWeight: FontWeight.w900,
              letterSpacing: -0.45,
            ),
          ),
          if (sale.isRoundTrip || sale.travellerCount > 1) ...<Widget>[
            const SizedBox(height: 6),
            Row(
              children: <Widget>[
                const Icon(
                  Icons.alt_route_rounded,
                  size: 13,
                  color: AppColors.gold,
                ),
                const SizedBox(width: AppSpacing.xs),
                Flexible(
                  child: Text(
                    <String>[
                      if (sale.isRoundTrip) 'Aller-retour',
                      if (sale.travellerCount > 1)
                        '${sale.travellerCount} voyageurs',
                    ].join(' · '),
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: const TextStyle(
                      color: AppColors.kora,
                      fontSize: 11,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ],
            ),
          ],
          const SizedBox(height: 5),
          Text(
            '${ventesDayMonth(sale.departsAt)} · '
            '${ventesTime(sale.departsAt)}$seats',
            style: AppTextStyles.caption(colors.textMuted),
          ),
          if (sale.travellerNames.isNotEmpty) ...<Widget>[
            const SizedBox(height: 2),
            Text(
              sale.travellerNames.join(', '),
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: AppTextStyles.caption(colors.textMuted),
            ),
          ],
          Container(
            height: 1,
            margin: const EdgeInsets.symmetric(vertical: AppSpacing.md),
            color: colors.line,
          ),
          Row(
            children: <Widget>[
              Expanded(
                child: Text(
                  <String>[
                    'Vendu ${ventesWhen(sale.soldAt)}',
                    if (sale.payment != null) sale.payment!.label,
                  ].join(' · '),
                  overflow: TextOverflow.ellipsis,
                  style: AppTextStyles.caption(colors.textMuted),
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Text(
                guichetMoney(sale.totalAmount, sale.currency),
                style: const TextStyle(
                  color: AppColors.kora,
                  fontSize: 15,
                  fontWeight: FontWeight.w900,
                ),
              ),
            ],
          ),
          if (withActions) ...<Widget>[
            const SizedBox(height: AppSpacing.md),
            TicketActionsBar(onAction: onAction!),
          ],
        ],
      ),
    );
  }
}

/// La recherche de « Mes ventes ».
class _SearchField extends StatefulWidget {
  const _SearchField({required this.query, required this.onChanged});

  final String query;
  final ValueChanged<String> onChanged;

  @override
  State<_SearchField> createState() => _SearchFieldState();
}

class _SearchFieldState extends State<_SearchField> {
  late final TextEditingController _controller = TextEditingController(
    text: widget.query,
  );

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return KoraInput(
      controller: _controller,
      hint: 'Nom, prénom, référence ou code billet',
      prefixIcon: Icons.search_rounded,
      onChanged: (String value) {
        widget.onChanged(value);
        setState(() {});
      },
    );
  }
}

class _OfflineNote extends StatelessWidget {
  const _OfflineNote();

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Row(
      children: <Widget>[
        Icon(Icons.cloud_off_rounded, size: 16, color: colors.textMuted),
        const SizedBox(width: AppSpacing.xs),
        Expanded(
          child: Text(
            'Hors connexion : statuts affichés tels que connus.',
            style: AppTextStyles.caption(colors.textMuted),
          ),
        ),
      ],
    );
  }
}

/// Onglet vide, avec un message par onglet.
class _EmptyTab extends StatelessWidget {
  const _EmptyTab({required this.filter});

  final MesVentesFilter filter;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final (String title, String message) = switch (filter) {
      MesVentesFilter.all => (
        'Aucune vente pour l’instant',
        'Les billets vendus au guichet depuis ce téléphone s’affichent ici.',
      ),
      MesVentesFilter.paid => (
        'Aucune vente payée',
        'Une vente apparaît ici dès que son paiement est confirmé.',
      ),
      MesVentesFilter.awaiting => (
        'Rien en attente',
        'Toutes vos réservations sont payées, annulées ou expirées.',
      ),
      MesVentesFilter.cancelled => (
        'Aucune annulation',
        'Les ventes annulées ou expirées sans paiement s’affichent ici.',
      ),
    };

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xl),
      child: Column(
        children: <Widget>[
          Icon(
            Icons.confirmation_number_outlined,
            size: 40,
            color: colors.textMuted,
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            title,
            textAlign: TextAlign.center,
            style: AppTextStyles.titleMedium(colors.textPrimary),
          ),
          const SizedBox(height: 4),
          Text(
            message,
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
        ],
      ),
    );
  }
}

/// Aucune vente ne répond à la recherche.
class _NoMatch extends StatelessWidget {
  const _NoMatch({required this.query});

  final String query;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xl),
      child: Column(
        children: <Widget>[
          Icon(Icons.search_off_rounded, size: 40, color: colors.textMuted),
          const SizedBox(height: AppSpacing.sm),
          Text(
            'Aucune vente pour « $query »',
            textAlign: TextAlign.center,
            style: AppTextStyles.titleMedium(colors.textPrimary),
          ),
          const SizedBox(height: 4),
          Text(
            'Cherchez un nom ou un prénom de voyageur, la référence de la '
            'vente ou le code d’un billet. Le code d’un billet est connu '
            'une fois ses billets affichés.',
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
        ],
      ),
    );
  }
}
