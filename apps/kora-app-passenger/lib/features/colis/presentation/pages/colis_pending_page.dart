import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/router/app_router.dart';
import '../../../../core/utils/title_color.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../bloc/colis_draft_cubit.dart';
import '../bloc/colis_parcel_cubit.dart';
import '../bloc/colis_payment_cubit.dart';
import '../widgets/colis_surface.dart';
import 'colis_checkout_args.dart';
import 'colis_missing_checkout.dart';

/// La demande est partie, sa confirmation se fait attendre.
///
/// C'est le seul écran d'attente du règlement, comme pour un billet, et
/// il attend la même chose : le verdict du serveur sur la tentative que
/// l'écran de passerelle vient d'ouvrir. Il relit tout seul, et ouvre le
/// reçu dès que le serveur conclut. Le levier de démonstration ne
/// subsiste que pour un parcours sans dossier serveur.
///
/// L'écran porte tout ce qu'il faut pour ne pas payer deux fois :
/// l'identifiant de la tentative, la répartition du montant, le numéro
/// débité et l'heure de la demande. Un voyageur qui doute relance un
/// second paiement — et c'est précisément ce qu'on veut lui éviter.
///
/// C'est ici, et nulle part ailleurs, que naît la référence officielle :
/// elle suit le paiement, jamais l'intention de payer.
class ColisPendingPage extends StatelessWidget {
  const ColisPendingPage({super.key, this.args});

  /// `null` si l'écran est ouvert sans données (lien profond).
  final ColisCheckoutArgs? args;

  @override
  Widget build(BuildContext context) => MultiBlocProvider(
    providers: [
      BlocProvider(create: (_) => getIt<ColisPaymentCubit>()),
      BlocProvider(create: (_) => getIt<ColisParcelCubit>()),
    ],
    child: _PendingBody(args: args),
  );
}

class _PendingBody extends StatefulWidget {
  const _PendingBody({this.args});

  final ColisCheckoutArgs? args;

  @override
  State<_PendingBody> createState() => _PendingBodyState();
}

class _PendingBodyState extends State<_PendingBody> {
  /// Cadence de relecture. Le serveur dit à quelle fréquence son
  /// prestataire tolère d'être interrogé ; à défaut, dix secondes,
  /// comme pour un billet.
  static const Duration _pollEvery = Duration(seconds: 10);

  /// Au bout de quoi l'attente cesse d'être normale et les secours
  /// apparaissent — relancer la vérification, renvoyer le push,
  /// changer de moyen.
  static const Duration _patience = Duration(seconds: 75);

  Timer? _poll;
  Timer? _lateness;

  /// L'attente dure plus que de raison.
  var _isLate = false;

  /// Une relecture est déjà en vol : on n'en empile pas une seconde.
  var _reading = false;

  @override
  void initState() {
    super.initState();

    final draft = context.read<ColisDraftCubit>().state;
    if (draft.paymentUuid == null) return;

    // La relecture est automatique, comme pour un billet : le voyageur
    // n'a pas à demander où en est son paiement. Le bouton de
    // vérification ne sert que si l'attente s'éternise.
    _poll = Timer.periodic(_pollEvery, (_) => unawaited(_refresh()));
    _lateness = Timer(_patience, () {
      if (mounted) setState(() => _isLate = true);
    });
  }

  @override
  void dispose() {
    _poll?.cancel();
    _lateness?.cancel();
    super.dispose();
  }

  /// Relit l'état connu du paiement, sans déranger le prestataire.
  Future<void> _refresh() async {
    if (_reading) return;
    _reading = true;

    final draft = context.read<ColisDraftCubit>().state;
    final parcelUuid = draft.parcelUuid;
    final paymentUuid = draft.paymentUuid;
    if (parcelUuid == null || paymentUuid == null) {
      // Le verrou se relâche même ici : sorti sans le rendre, il
      // bloquait définitivement toute relecture ultérieure.
      _reading = false;

      return;
    }

    final payments = context.read<ColisPaymentCubit>();
    await payments.refresh(parcelUuid: parcelUuid, paymentUuid: paymentUuid);
    _reading = false;

    if (!mounted || !payments.state.isConfirmed) return;

    await _openReceipt(parcelUuid);
  }

  /// Demande au serveur d'interroger le prestataire **maintenant**.
  ///
  /// C'est le geste explicite du voyageur, « j'ai payé » : le serveur
  /// va chercher l'issue chez l'encaisseur et conclut lui-même. L'app
  /// ne décide jamais qu'un paiement est passé — elle lit.
  Future<void> _verify() async {
    final draft = context.read<ColisDraftCubit>().state;
    final parcelUuid = draft.parcelUuid;
    final paymentUuid = draft.paymentUuid;
    if (parcelUuid == null || paymentUuid == null) return;

    final payments = context.read<ColisPaymentCubit>();
    await payments.verify(parcelUuid: parcelUuid, paymentUuid: paymentUuid);

    if (!mounted) return;

    if (!payments.state.isConfirmed) {
      KoraToaster.show(
        context,
        payments.state.message ?? context.l10n.colisPendingText,
      );

      return;
    }

    await _openReceipt(parcelUuid);
  }

  /// Le serveur a conclu : la référence officielle vient de lui, relue
  /// sur le colis. L'app n'en invente aucune.
  Future<void> _openReceipt(String parcelUuid) async {
    _poll?.cancel();

    final drafts = context.read<ColisDraftCubit>();
    final parcel = await context.read<ColisParcelCubit>().load(parcelUuid);

    if (!mounted) return;

    if (parcel?.reference case final reference?) {
      drafts.settle(reference);
    }

    // `pushReplacement` : le reçu ne doit pas ramener à une attente
    // déjà close.
    context.pushReplacement(AppRouter.colisReceiptPath);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final args = widget.args;
    final verifying = context.watch<ColisPaymentCubit>().state.isVerifying;

    if (args == null) return const ColisMissingCheckout();

    final payer = args.payerLabel ?? args.gateway.name;

    return BlocBuilder<ColisDraftCubit, ColisDraft>(
      builder: (context, draft) => Scaffold(
        body: SafeArea(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 18),
            child: ListView(
              children: [
                const SizedBox(height: AppSpacing.lg),
                // La maquette n'emploie pas le médaillon des succès :
                // rien n'est acquis ici, et un grand disque coché
                // ferait croire au contraire.
                _PendingHeader(
                  transactionId: colisNewTransactionId(
                    args.startedAt ?? DateTime.now(),
                  ),
                ),
                const SizedBox(height: AppSpacing.sm),
                // Un seul bloc, comme la maquette : le montant dû en
                // tête, puis sa répartition, le canal de l'opérateur et
                // le trajet, chacun dans son encart. Trois cartes
                // séparées faisaient trois sujets là où il n'y en a
                // qu'un — ce qu'on paie, et par où.
                _DueBlock(args: args, draft: draft, payer: payer),
                const SizedBox(height: AppSpacing.sm),
                // Le message qui évite le double débit, sur le jaune
                // d'information et non sur une note grise : c'est la
                // seule chose que le payeur doive lire avant de toucher
                // quoi que ce soit.
                KoraAlert(
                  variant: KoraAlertVariant.info,
                  icon: Icons.security_outlined,
                  title: l10n.colisNoDoublePayTitle,
                  message: l10n.colisNoDoublePayText,
                ),
                const SizedBox(height: AppSpacing.sm),
                // Le levier de démonstration ne subsiste que pour un
                // parcours sans dossier serveur. Dès qu'un paiement
                // réel est ouvert, c'est le serveur qui conclut, et
                // simuler une confirmation annoncerait une référence
                // que personne n'a émise.
                if (draft.paymentUuid == null) ...[
                  KoraButton(
                    label: l10n.colisPendingSimulate,
                    variant: KoraButtonVariant.secondary,
                    icon: Icons.check_rounded,
                    iconPosition: KoraButtonIconPosition.edges,
                    onPressed: () {
                      final now = DateTime.now();
                      context.read<ColisDraftCubit>().settle(
                        colisNewReference(now),
                        // Ce que le reçu devra redire des mois plus
                        // tard : la somme encaissée, par quoi, quand,
                        // et sous quel identifiant.
                        settlement: ColisSettlement(
                          amount: draft.total,
                          method: payer,
                          transactionId: colisNewTransactionId(
                            args.startedAt ?? now,
                          ),
                          settledAt: now,
                        ),
                      );
                      // `pushReplacement` : le reçu ne doit pas ramener
                      // à une attente déjà close.
                      context.pushReplacement(AppRouter.colisReceiptPath);
                    },
                  ),
                  const SizedBox(height: AppSpacing.md),
                ],
                // L'écran relit le paiement tout seul : le voyageur
                // n'a pas à demander où il en est, et le reçu s'ouvre
                // dès que le serveur conclut.
                //
                // Le bouton n'apparaît donc que si l'attente
                // s'éternise. Il demande alors au serveur d'interroger
                // le prestataire sur-le-champ, au lieu d'attendre la
                // prochaine relecture.
                if (_isLate || draft.paymentUuid == null) ...[
                  KoraButton(
                    label: l10n.colisCheckStatus,
                    icon: Icons.refresh_rounded,
                    iconPosition: KoraButtonIconPosition.edges,
                    // La relecture est en vol : le bouton le montre,
                    // comme à l'achat d'un billet. Muet, il laissait
                    // croire que le geste n'avait rien déclenché, et le
                    // payeur le pressait une seconde fois.
                    isLoading: verifying,
                    // Sans paiement serveur, il n'y a rien à relire :
                    // l'écran redit ce qu'il attend.
                    onPressed: draft.paymentUuid == null
                        ? () => KoraToaster.show(context, l10n.colisPendingText)
                        : (verifying ? null : () => unawaited(_verify())),
                  ),
                  const SizedBox(height: 10),
                ],
                // Les deux secours, côte à côte et sur fond blanc,
                // comme la maquette : renvoyer le push ne crée pas une
                // seconde dette, changer de moyen n'annule pas la
                // tentative en cours. Empilés en pleine largeur, ils
                // pesaient autant que la relecture du statut.
                Row(
                  children: [
                    if (args.payerPhone != null) ...[
                      Expanded(
                        child: ColisFlatAction(
                          label: l10n.colisResendPush,
                          icon: Icons.send_to_mobile_outlined,
                          tint: context.koraTitleColor,
                          height: 46,
                          onTap: () =>
                              KoraToaster.show(context, l10n.colisPushSent),
                        ),
                      ),
                      const SizedBox(width: 10),
                    ],
                    Expanded(
                      child: ColisFlatAction(
                        label: l10n.colisPendingSwitch,
                        icon: Icons.arrow_back_rounded,
                        tint: koraColors.textMuted,
                        height: 46,
                        onTap: () => context.pop(),
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: AppSpacing.md),
                // L'assistance, discrète et centrée : on ne la cherche
                // que si l'opérateur ne répond pas.
                Center(
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        Icons.headset_mic_outlined,
                        size: 15,
                        color: koraColors.textMuted,
                      ),
                      const SizedBox(width: 7),
                      Flexible(
                        child: Text(
                          l10n.colisOperatorSupport(kColisSupportPhone),
                          textAlign: TextAlign.center,
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
                const _FailurePreview(),
                const SizedBox(height: AppSpacing.xl),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// Ce qu'on doit, comment il se répartit, par quel canal il part, et ce
/// qu'il paie.
///
/// La maquette tient les quatre dans une seule carte blanche : le
/// montant en tête, puis trois encarts. Sans elle, le payeur voyait un
/// montant partiel sur sa facture d'opérateur et croyait à une erreur.
class _DueBlock extends StatelessWidget {
  const _DueBlock({
    required this.args,
    required this.draft,
    required this.payer,
  });

  final ColisCheckoutArgs args;
  final ColisDraft draft;
  final String payer;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Container(
      padding: const EdgeInsets.all(14),
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          // Le montant, seul en tête : son intitulé en surtitre à
          // gauche, la somme en gros à droite.
          Row(
            crossAxisAlignment: CrossAxisAlignment.end,
            children: [
              Expanded(
                child: Text(
                  l10n.colisTotalDue.toUpperCase(),
                  style: AppTextStyles.eyebrow(koraColors.textMuted),
                ),
              ),
              const SizedBox(width: 10),
              _Amount(amount: l10n.colisAmount(draft.total)),
            ],
          ),
          const SizedBox(height: 12),
          // La répartition : ce que le solde couvre, ce que l'opérateur
          // encaisse, et sur quoi porte le total.
          Container(
            padding: const EdgeInsets.all(12),
            decoration: colisInsetDecoration(context),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                if (args.walletApplied > 0) ...[
                  _SplitLine(
                    icon: Icons.account_balance_wallet_outlined,
                    label: l10n.colisWalletTitle,
                    value: l10n.colisAmount(args.walletApplied),
                  ),
                  const SizedBox(height: 8),
                ],
                _SplitLine(
                  icon: Icons.phonelink_ring_outlined,
                  label: payer,
                  value: l10n.colisAmount(args.due),
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      // Hors taxe et TVA, tels que le serveur les a
                      // arrêtés. La ligne disait « fret + scellé »
                      // pris de la grille locale : 1 500 et 300 sous
                      // un total de 1 200, trois chiffres qui ne
                      // tombaient pas juste.
                      child: Text(switch (draft.settledQuote) {
                        final quote? => l10n.colisSplitDetail(
                          l10n.colisAmount(quote.net),
                          l10n.colisAmount(quote.tax),
                        ),
                        null => '',
                      }, style: AppTextStyles.caption(koraColors.textMuted)),
                    ),
                    const SizedBox(width: 8),
                    Text(
                      l10n.colisSplitSettled,
                      style: const TextStyle(
                        color: AppColors.digital,
                        fontSize: 11,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
          const SizedBox(height: 10),
          _Channel(args: args, payer: payer),
          const SizedBox(height: 10),
          _ParcelLine(draft: draft),
        ],
      ),
    );
  }
}

/// La somme, en gros, et son unité en petit à côté.
class _Amount extends StatelessWidget {
  const _Amount({required this.amount});

  /// Déjà mis en forme — « 2 500 FCFA ».
  final String amount;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;
    // L'unité se détache du nombre : les milliers, eux, sont séparés par
    // une espace insécable, qui ne se coupe donc pas ici.
    final cut = amount.lastIndexOf(' ');
    final figure = cut == -1 ? amount : amount.substring(0, cut);
    final unit = cut == -1 ? null : amount.substring(cut + 1);

    return Row(
      mainAxisSize: MainAxisSize.min,
      crossAxisAlignment: CrossAxisAlignment.baseline,
      textBaseline: TextBaseline.alphabetic,
      children: [
        Text(
          figure,
          style: TextStyle(
            color: context.koraTitleColor,
            fontSize: 24,
            fontWeight: FontWeight.w900,
            fontFeatures: const [FontFeature.tabularFigures()],
          ),
        ),
        if (unit case final unit?) ...[
          const SizedBox(width: 4),
          Text(
            unit,
            style: TextStyle(
              color: koraColors.textMuted,
              fontSize: 13,
              fontWeight: FontWeight.w700,
            ),
          ),
        ],
      ],
    );
  }
}

/// Une part du règlement : d'où elle vient, combien elle couvre.
class _SplitLine extends StatelessWidget {
  const _SplitLine({
    required this.icon,
    required this.label,
    required this.value,
  });

  final IconData icon;
  final String label;
  final String value;

  @override
  Widget build(BuildContext context) {
    final koraColors = context.koraColors;

    return Row(
      children: [
        Icon(icon, size: 16, color: koraColors.textMuted),
        const SizedBox(width: 7),
        Expanded(
          child: Text(
            label,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: AppTextStyles.body(koraColors.textMuted),
          ),
        ),
        const SizedBox(width: 10),
        Text(
          value,
          style: TextStyle(
            color: context.koraTitleColor,
            fontSize: 13,
            fontWeight: FontWeight.w800,
          ),
        ),
      ],
    );
  }
}

/// Le canal de l'opérateur : qui encaisse, sur quel numéro, où en est
/// l'invite, et depuis combien de temps la session court.
class _Channel extends StatelessWidget {
  const _Channel({required this.args, required this.payer});

  final ColisCheckoutArgs args;
  final String payer;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final startedAt = args.startedAt;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: colisInsetDecoration(context),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            children: [
              Container(
                width: 28,
                height: 28,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: AppColors.gold.withValues(alpha: 0.3),
                ),
                child: Icon(
                  Icons.cell_tower_rounded,
                  size: 16,
                  color: context.koraTitleColor,
                ),
              ),
              const SizedBox(width: 9),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      payer,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(
                        color: context.koraTitleColor,
                        fontSize: 13,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    // Le numéro débité : c'est sur ce téléphone-là que
                    // l'invite est partie, et pas un autre.
                    if (args.payerPhone case final phone?) ...[
                      const SizedBox(height: 1),
                      Text(
                        phone,
                        style: AppTextStyles.caption(koraColors.textMuted),
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(width: 8),
              // L'invite est partie : la maquette le dit en pastille
              // bleue, un fait acquis et non une alerte.
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 4),
                decoration: BoxDecoration(
                  color: AppColors.digital.withValues(alpha: 0.12),
                  borderRadius: BorderRadius.circular(AppRadius.pill),
                ),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    const Icon(
                      Icons.done_rounded,
                      size: 13,
                      color: AppColors.digital,
                    ),
                    const SizedBox(width: 4),
                    Text(
                      l10n.colisPushSent,
                      style: const TextStyle(
                        color: AppColors.digital,
                        fontSize: 10,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: 9),
          Row(
            children: [
              if (startedAt != null) ...[
                Icon(
                  Icons.schedule_rounded,
                  size: 14,
                  color: koraColors.textMuted,
                ),
                const SizedBox(width: 5),
                Expanded(
                  child: Text(
                    l10n.colisInitiatedAt(_clock(startedAt)),
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ),
              ] else
                const Spacer(),
              const SizedBox(width: 8),
              // Le délai qui court : c'est la seule mise en garde de
              // l'encart, et elle se dit en ambre, pas en pastille.
              Text(
                l10n.colisSessionActive(kColisPaymentSessionMinutes),
                style: const TextStyle(
                  color: AppColors.warning,
                  fontSize: 11,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }

  /// `14:18` — l'heure seule, qui suffit à situer l'attente.
  static String _clock(DateTime time) {
    final hour = time.hour.toString().padLeft(2, '0');
    final minute = time.minute.toString().padLeft(2, '0');
    return '$hour:$minute';
  }
}

/// Ce qu'on est en train de payer, en une ligne : d'où à où, et quel
/// poids a servi au calcul.
class _ParcelLine extends StatelessWidget {
  const _ParcelLine({required this.draft});

  final ColisDraft draft;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final origin = draft.originHub;
    final destination = draft.destinationHub;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: colisInsetDecoration(context),
      child: Row(
        children: [
          Icon(
            Icons.local_shipping_outlined,
            size: 19,
            color: context.koraTitleColor,
          ),
          const SizedBox(width: 9),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(
                  '${origin?.city ?? ''} (${origin?.name ?? ''}) → '
                  '${destination?.city ?? ''} (${destination?.name ?? ''})',
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 12.5,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 1),
                Text(
                  l10n.colisParcelLine(colisWeightText(draft.billableWeightKg)),
                  style: AppTextStyles.caption(koraColors.textMuted),
                ),
              ],
            ),
          ),
          const SizedBox(width: 8),
          // Le colis est scellé : le bouclier le redit à l'endroit même
          // où l'on vérifie ce qu'on paie.
          Icon(
            Icons.verified_user_outlined,
            size: 17,
            color: koraColors.textMuted,
          ),
        ],
      ),
    );
  }
}

/// Ce qui arrive si l'opérateur refuse, replié par défaut.
///
/// Un refus inquiète surtout parce qu'on ne sait pas si le compte a été
/// débité. La réponse se lit ici, avant l'échec plutôt qu'après.
class _FailurePreview extends StatefulWidget {
  const _FailurePreview();

  @override
  State<_FailurePreview> createState() => _FailurePreviewState();
}

class _FailurePreviewState extends State<_FailurePreview> {
  var _open = false;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Container(
      decoration: BoxDecoration(
        color: koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        boxShadow: kColisCardShadow,
      ),
      clipBehavior: Clip.antiAlias,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          InkWell(
            onTap: () => setState(() => _open = !_open),
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Row(
                children: [
                  Icon(
                    Icons.troubleshoot_rounded,
                    size: 17,
                    color: koraColors.textMuted,
                  ),
                  const SizedBox(width: 9),
                  Expanded(
                    child: Text(
                      l10n.colisFailurePreview,
                      style: TextStyle(
                        color: context.koraTitleColor,
                        fontSize: 13,
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  ),
                  Icon(
                    _open
                        ? Icons.expand_less_rounded
                        : Icons.expand_more_rounded,
                    color: koraColors.textMuted,
                  ),
                ],
              ),
            ),
          ),
          if (_open)
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 0, 14, 14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Row(
                    children: [
                      const Icon(
                        Icons.cancel_outlined,
                        size: 15,
                        color: AppColors.danger,
                      ),
                      const SizedBox(width: 7),
                      Text(
                        l10n.colisFailureTitle,
                        style: TextStyle(
                          color: context.koraTitleColor,
                          fontSize: 12,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 4),
                  Text(
                    l10n.colisFailureReason,
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                  const SizedBox(height: 6),
                  Text(
                    l10n.colisFailureText,
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ],
              ),
            ),
        ],
      ),
    );
  }
}

/// L'en-tête de l'attente : l'état, l'identifiant, et ce qui n'existe
/// pas encore.
///
/// Pas le médaillon des succès : à cette seconde rien n'est acquis, et
/// un grand disque coché ferait croire au contraire. La maquette pose
/// une carte, une pastille d'état, l'identifiant de la tentative, puis
/// l'avertissement sur la référence absente.
class _PendingHeader extends StatelessWidget {
  const _PendingHeader({required this.transactionId});

  final String transactionId;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final muted = koraColors.textMuted;

    // Card blanche, comme avant, et non le pavé marine : l'attente
    // n'est pas un verdict. Le marine est la couleur des cards qui
    // annoncent un fait acquis — un envoi enregistré, un billet émis —
    // et il donnait à l'écran le poids d'un règlement conclu alors que
    // rien ne l'est encore. L'état se lit à la pastille et aux flèches
    // qui tournent, pas au fond.
    return KoraCard(
      padding: const EdgeInsets.all(14),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        mainAxisSize: MainAxisSize.min,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                padding: const EdgeInsets.symmetric(
                  horizontal: 10,
                  vertical: 5,
                ),
                decoration: BoxDecoration(
                  color: AppColors.gold.withValues(alpha: 0.18),
                  borderRadius: BorderRadius.circular(AppRadius.pill),
                ),
                child: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Container(
                      width: 6,
                      height: 6,
                      decoration: const BoxDecoration(
                        shape: BoxShape.circle,
                        color: AppColors.gold,
                      ),
                    ),
                    const SizedBox(width: 6),
                    Text(
                      l10n.colisPendingTag.toUpperCase(),
                      // Sur blanc, le doré seul passerait inaperçu :
                      // c'est le bleu KORA qui porte le libellé, la
                      // pastille gardant son point d'or.
                      style: AppTextStyles.eyebrow(context.koraTitleColor),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 10),
              // L'identifiant de la tentative : la référence KC-
              // n'existe pas encore, et c'est celui-ci qu'on donne à
              // l'assistance en attendant.
              Expanded(
                child: Text(
                  l10n.colisTransactionId(transactionId),
                  textAlign: TextAlign.end,
                  maxLines: 2,
                  style: AppTextStyles.caption(muted),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Container(
                width: 46,
                height: 46,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  // Le marine passe sur la tuile : les flèches dorées y
                  // gardent le contraste qu'elles avaient sur le fond.
                  color: AppColors.kora,
                  borderRadius: BorderRadius.circular(AppRadius.md),
                ),
                child: const _TurningSync(),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      l10n.colisPendingTitle,
                      style: TextStyle(
                        color: context.koraTitleColor,
                        fontSize: 17,
                        height: 1.2,
                        fontWeight: FontWeight.w900,
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      l10n.colisPendingText,
                      style: AppTextStyles.caption(muted),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Container(
            padding: const EdgeInsets.all(12),
            decoration: BoxDecoration(
              color: koraColors.background,
              borderRadius: BorderRadius.circular(AppRadius.sm),
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Icon(Icons.info_outline_rounded, size: 19, color: muted),
                const SizedBox(width: 10),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(
                        l10n.colisNoReferenceTitle,
                        style: TextStyle(
                          color: context.koraTitleColor,
                          fontSize: 12,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 3),
                      Text(
                        l10n.colisNoReferenceText,
                        style: AppTextStyles.caption(muted),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// Les deux flèches qui tournent, le temps que l'opérateur réponde.
///
/// Un écran d'attente immobile ne se distingue pas d'un écran figé : le
/// payeur, sans rien qui bouge, croyait l'app bloquée et relançait son
/// paiement. La rotation ne dit rien de plus que la pastille
/// « Confirmation en cours » — elle le dit sans qu'on ait à lire.
class _TurningSync extends StatefulWidget {
  const _TurningSync();

  @override
  State<_TurningSync> createState() => _TurningSyncState();
}

class _TurningSyncState extends State<_TurningSync>
    with SingleTickerProviderStateMixin {
  /// Un tour toutes les deux secondes : assez lent pour qu'on y lise une
  /// attente plutôt qu'un chargement, assez vif pour qu'on le voie.
  late final AnimationController _turn = AnimationController(
    vsync: this,
    duration: const Duration(seconds: 2),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    // Le système peut demander moins d'animation — vestibulaire, ou
    // simple économie de batterie. On le respecte : la pastille et le
    // titre disent alors seuls ce qu'il faut, et rien ne tourne.
    //
    // C'est ici et non dans `build` : lancer un ticker en construisant
    // l'arbre est un effet de bord, et `didChangeDependencies` est le
    // seul endroit qui voie le `MediaQuery` avant le premier rendu.
    if (MediaQuery.disableAnimationsOf(context)) {
      _turn.stop();
    } else if (!_turn.isAnimating) {
      unawaited(_turn.repeat());
    }
  }

  @override
  void dispose() {
    _turn.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => RotationTransition(
    turns: _turn,
    child: const Icon(Icons.sync_rounded, size: 24, color: AppColors.gold),
  );
}
