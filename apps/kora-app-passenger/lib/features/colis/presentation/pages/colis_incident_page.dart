import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:flutter_design_system/flutter_design_system.dart';
import 'package:go_router/go_router.dart';

import '../../../../core/di/injector.dart';
import '../../../../core/l10n/app_localization.dart';
import '../../../../core/utils/title_color.dart';
import '../../data/datasources/colis_network_mock.dart';
import '../../domain/entities/colis_parcel.dart';
import '../bloc/colis_incident_cubit.dart';
import '../widgets/colis_surface.dart';
import 'colis_shipments_page.dart';

/// Ce qui a pu arriver au colis, et qui décide de l'instruction.
///
/// Trois motifs, pas un champ libre : la cellule litiges ne traite pas un
/// colis introuvable comme un emballage écrasé, et c'est le motif qui
/// oriente le dossier dès son ouverture.
enum ColisIncidentReason {
  /// Colis introuvable, non localisé au hub intermédiaire.
  loss,

  /// Emballage ou scellé détérioré, écrasé, ouvert.
  damage,

  /// Anomalie de remise : refus au guichet, transfert non conforme.
  custody;

  /// La nature telle que le serveur la nomme.
  ///
  /// `POST parcels/{uuid}/incidents` n'accepte que ces trois valeurs,
  /// et renvoie 422 sur toute autre : le vocabulaire de l'écran et
  /// celui de l'API se tiennent ici, en un seul endroit.
  String get kind => switch (this) {
    ColisIncidentReason.loss => ColisIncidentCubit.loss,
    ColisIncidentReason.damage => ColisIncidentCubit.damage,
    ColisIncidentReason.custody => ColisIncidentCubit.discrepancy,
  };
}

/// Le colis sur lequel on ouvre un dossier.
///
/// L'écran ne travaille plus sur une référence seule : le serveur
/// identifie le colis par son UUID, et seul un dossier qui appartient
/// au compte peut être signalé.
class ColisIncidentArgs {
  const ColisIncidentArgs({required this.parcelUuid, required this.parcel});

  final String parcelUuid;

  /// Le dossier déjà lu par l'écran appelant : le signalement ne le
  /// relit pas, il n'a besoin que de le rappeler.
  final ColisParcel parcel;
}

/// Écran — « Signalement d'incident ».
///
/// Le seul écran du module qui ouvre un dossier plutôt que d'en suivre
/// un. Il se lit depuis le suivi, quand ce que montre le suivi ne
/// correspond plus à ce que le voyageur constate.
///
/// Le dossier part à `POST parcels/{uuid}/incidents`, et le numéro
/// affiché est celui que le serveur rend. Un signalement ouvert depuis
/// l'app n'est jamais bloquant : seul le guichet peut retenir un colis.
class ColisIncidentPage extends StatelessWidget {
  const ColisIncidentPage({super.key, this.args});

  /// Le colis concerné. Sans lui, l'écran le dit plutôt que d'ouvrir
  /// un formulaire qui n'aboutira nulle part.
  final ColisIncidentArgs? args;

  @override
  Widget build(BuildContext context) {
    final held = args;

    if (held == null) return const _NoParcel();

    return BlocProvider(
      create: (_) => getIt<ColisIncidentCubit>(),
      child: _IncidentForm(args: held),
    );
  }
}

/// L'écran ouvert sans colis — un lien profond, ou un redémarrage à
/// chaud. Un cul-de-sac nommé plutôt qu'un formulaire sans
/// destinataire.
class _NoParcel extends StatelessWidget {
  const _NoParcel();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;

    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeaderless(
                eyebrow: l10n.colisIncidentEyebrow,
                title: l10n.colisIncidentTitle,
              ),
              ColisNote(
                icon: Icons.inventory_2_outlined,
                title: l10n.colisIncidentNoParcelTitle,
                message: l10n.colisIncidentNoParcelText,
              ),
              const Spacer(),
              KoraButton(
                label: l10n.colisBackToParcels,
                onPressed: () => context.go('/colis'),
              ),
              const SizedBox(height: AppSpacing.lg),
            ],
          ),
        ),
      ),
    );
  }
}

class _IncidentForm extends StatefulWidget {
  const _IncidentForm({required this.args});

  final ColisIncidentArgs args;

  @override
  State<_IncidentForm> createState() => _ColisIncidentPageState();
}

class _ColisIncidentPageState extends State<_IncidentForm> {
  static const int _maxLength = 500;

  /// En deçà, la cellule litiges rappelle pour demander des précisions,
  /// et le dossier perd les 24 h qu'on promet.
  static const int _minLength = 40;

  final _description = TextEditingController();

  ColisIncidentReason? _reason;

  @override
  void dispose() {
    _description.dispose();
    super.dispose();
  }

  bool get _canSend =>
      _reason != null && _description.text.trim().length >= _minLength;

  /// Dépose le signalement, et laisse l'état du cubit dire la suite.
  ///
  /// Le message d'échec est celui du serveur quand il en donne un :
  /// un colis sans référence, un quota atteint ou un dossier déjà
  /// ouvert ne se disent pas de la même façon.
  Future<void> _send() async {
    final reason = _reason;
    if (reason == null) return;

    final cubit = context.read<ColisIncidentCubit>();
    final opened = await cubit.report(
      parcelUuid: widget.args.parcelUuid,
      kind: reason.kind,
      description: _description.text.trim(),
    );

    if (!mounted || opened != null) return;

    KoraToaster.show(
      context,
      cubit.state.message ?? context.l10n.colisIncidentFailed,
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final parcel = widget.args.parcel;
    final claim = context.watch<ColisIncidentCubit>().state;
    final sent = claim.uuid != null;

    return Scaffold(
      body: SafeArea(
        bottom: false,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 18),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ScreenHeaderless(
                eyebrow: l10n.colisIncidentEyebrow,
                title: l10n.colisIncidentTitle,
              ),
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                  children: [
                    Text(
                      l10n.colisIncidentLead,
                      style: AppTextStyles.body(koraColors.textMuted),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    // Le colis concerné, rappelé : un signalement sans
                    // référence n'est pas instruisible.
                    _ParcelRecap(parcel: parcel),
                    const SizedBox(height: AppSpacing.md),
                    Text(
                      l10n.colisIncidentReasonLabel,
                      style: TextStyle(
                        color: context.koraTitleColor,
                        fontSize: 14,
                        fontWeight: FontWeight.w900,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Text(
                      l10n.colisIncidentSingleChoice,
                      style: AppTextStyles.caption(koraColors.textMuted),
                    ),
                    const SizedBox(height: 9),
                    for (final reason in ColisIncidentReason.values) ...[
                      _ReasonTile(
                        reason: reason,
                        selected: _reason == reason,
                        onTap: () => setState(() => _reason = reason),
                      ),
                      const SizedBox(height: 8),
                    ],
                    const SizedBox(height: AppSpacing.sm),
                    Row(
                      children: [
                        Expanded(
                          child: Text(
                            l10n.colisIncidentDescriptionLabel,
                            style: TextStyle(
                              color: context.koraTitleColor,
                              fontSize: 14,
                              fontWeight: FontWeight.w900,
                            ),
                          ),
                        ),
                        Text(
                          '${_description.text.characters.length}'
                          '/$_maxLength',
                          style: AppTextStyles.caption(koraColors.textMuted),
                        ),
                      ],
                    ),
                    const SizedBox(height: 7),
                    // Un `TextField` nu plutôt qu'un `KoraInput` : le
                    // composant du design system ne tient qu'une ligne,
                    // et une description d'incident en demande cinq.
                    TextField(
                      controller: _description,
                      maxLines: 5,
                      maxLength: _maxLength,
                      onChanged: (_) => setState(() {}),
                      style: AppTextStyles.body(context.koraTitleColor),
                      decoration: InputDecoration(
                        counterText: '',
                        hintText: l10n.colisIncidentDescriptionHint,
                        filled: true,
                        fillColor: koraColors.surface,
                        border: OutlineInputBorder(
                          borderRadius: BorderRadius.circular(AppRadius.md),
                          borderSide: BorderSide(color: koraColors.line),
                        ),
                        enabledBorder: OutlineInputBorder(
                          borderRadius: BorderRadius.circular(AppRadius.md),
                          borderSide: BorderSide(color: koraColors.line),
                        ),
                      ),
                    ),
                    const SizedBox(height: 6),
                    // Pourquoi on demande du détail : c'est lui qui
                    // permet l'instruction immédiate, sans rappel.
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Icon(
                          _canSend
                              ? Icons.check_circle_outline_rounded
                              : Icons.info_outline_rounded,
                          size: 15,
                          color: _canSend
                              ? AppColors.success
                              : koraColors.textMuted,
                        ),
                        const SizedBox(width: 7),
                        Expanded(
                          child: Text(
                            l10n.colisIncidentDescriptionHelp,
                            style: AppTextStyles.caption(koraColors.textMuted),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: AppSpacing.md),
                    ColisNote(
                      icon: Icons.verified_outlined,
                      title: l10n.colisGuaranteeTitle,
                      message: l10n.colisGuaranteeText,
                    ),
                    // Le récépissé n'apparaît qu'après l'envoi : avant,
                    // il n'y a pas de dossier, et en montrer un serait
                    // promettre une prise en charge qui n'existe pas.
                    // L'écran en montrait un aperçu grisé, numéro
                    // compris — un numéro composé par l'app, qui ne
                    // désignait rien chez personne.
                    if (claim.uuid case final claimUuid?) ...[
                      const SizedBox(height: AppSpacing.md),
                      Text(
                        l10n.colisClaimOpened.toUpperCase(),
                        style: AppTextStyles.eyebrow(koraColors.textMuted),
                      ),
                      const SizedBox(height: 8),
                      _Receipt(parcel: parcel, claim: claimUuid),
                    ],
                    const SizedBox(height: AppSpacing.md),
                    _ClaimsSupport(),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.lg),
                child: KoraButton(
                  label: sent ? l10n.colisIncidentSent : l10n.colisIncidentSend,
                  icon: Icons.send_rounded,
                  iconPosition: KoraButtonIconPosition.edges,
                  isLoading: claim.isSending,
                  // Inerte tant que le dossier n'est pas instruisible :
                  // un signalement sans motif ni détail revient par
                  // téléphone, et perd les 24 h promises.
                  onPressed: _canSend && !sent && !claim.isSending
                      ? () => unawaited(_send())
                      : null,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// Le colis concerné par le signalement.
class _ParcelRecap extends StatelessWidget {
  const _ParcelRecap({required this.parcel});

  final ColisParcel parcel;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final line = parcel.lineName;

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
          Row(
            children: [
              Icon(
                Icons.inventory_2_outlined,
                size: 17,
                color: context.koraTitleColor,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  l10n.colisCertifiedParcel,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 13,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
              // La ligne n'est nommée qu'une fois un départ affecté :
              // avant, il n'y a pas de car à citer.
              if (line != null && line.isNotEmpty)
                KoraTag(
                  label: l10n.colisLineTag(line),
                  variant: KoraTagVariant.outline,
                ),
            ],
          ),
          const SizedBox(height: 10),
          Text(
            l10n.colisTrackingNumber.toUpperCase(),
            style: AppTextStyles.eyebrow(koraColors.textMuted),
          ),
          const SizedBox(height: 2),
          Text(
            parcel.reference ?? l10n.colisNoReferenceYet,
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 15,
              fontWeight: FontWeight.w900,
              fontFeatures: const [FontFeature.tabularFigures()],
            ),
          ),
          const SizedBox(height: 10),
          // Le comptoir quand le serveur le nomme, la ville sinon :
          // `GET parcels` ne publie pas toujours le hub.
          Text(
            '${parcel.depositHubLabel ?? parcel.origin ?? ''}'
            '  →  '
            '${parcel.destinationHubLabel ?? parcel.destination ?? ''}',
            style: TextStyle(
              color: context.koraTitleColor,
              fontSize: 12,
              height: 1.3,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (parcel.senderName case final sender?) ...[
            const SizedBox(height: 8),
            Row(
              children: [
                Icon(
                  Icons.verified_user_outlined,
                  size: 15,
                  color: koraColors.textMuted,
                ),
                const SizedBox(width: 7),
                Expanded(
                  child: Text(
                    '${l10n.colisSender} : $sender',
                    style: AppTextStyles.caption(koraColors.textMuted),
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }
}

/// Un motif de réclamation, avec ce qu'il recouvre.
class _ReasonTile extends StatelessWidget {
  const _ReasonTile({
    required this.reason,
    required this.selected,
    required this.onTap,
  });

  final ColisIncidentReason reason;
  final bool selected;
  final VoidCallback onTap;

  IconData get _icon => switch (reason) {
    ColisIncidentReason.loss => Icons.search_off_rounded,
    ColisIncidentReason.damage => Icons.broken_image_outlined,
    ColisIncidentReason.custody => Icons.swap_horizontal_circle_outlined,
  };

  String _title(AppLocalization l10n) => switch (reason) {
    ColisIncidentReason.loss => l10n.colisReasonLossTitle,
    ColisIncidentReason.damage => l10n.colisReasonDamageTitle,
    ColisIncidentReason.custody => l10n.colisReasonCustodyTitle,
  };

  String _text(AppLocalization l10n) => switch (reason) {
    ColisIncidentReason.loss => l10n.colisReasonLossText,
    ColisIncidentReason.damage => l10n.colisReasonDamageText,
    ColisIncidentReason.custody => l10n.colisReasonCustodyText,
  };

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Semantics(
      button: true,
      selected: selected,
      label: _title(l10n),
      child: Material(
        // Le choix retenu passe en gris, pas en doré : c'est une
        // sélection dans une liste, pas une action à déclencher.
        color: selected ? koraColors.background : koraColors.surface,
        borderRadius: BorderRadius.circular(AppRadius.md),
        child: InkWell(
          onTap: onTap,
          borderRadius: BorderRadius.circular(AppRadius.md),
          child: Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(AppRadius.md),
              boxShadow: selected ? null : kColisCardShadow,
            ),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                // Le bouton radio en tête de ligne : la maquette dit
                // d'emblée qu'un seul motif se choisit.
                Padding(
                  padding: const EdgeInsets.only(top: 1),
                  child: Icon(
                    selected
                        ? Icons.radio_button_checked_rounded
                        : Icons.radio_button_unchecked_rounded,
                    size: 20,
                    color: selected
                        ? context.koraTitleColor
                        : koraColors.textMuted,
                  ),
                ),
                const SizedBox(width: 11),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Row(
                        children: [
                          Icon(_icon, size: 17, color: context.koraTitleColor),
                          const SizedBox(width: 7),
                          Expanded(
                            child: Text(
                              _title(l10n),
                              style: TextStyle(
                                color: context.koraTitleColor,
                                fontSize: 14,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ],
                      ),
                      const SizedBox(height: 2),
                      Text(
                        _text(l10n),
                        style: AppTextStyles.caption(koraColors.textMuted),
                      ),
                    ],
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// L'accusé de réception du signalement, tel que le serveur le rend.
class _Receipt extends StatelessWidget {
  const _Receipt({required this.parcel, required this.claim});

  final ColisParcel parcel;

  /// Le dossier ouvert par l'API. C'est lui qu'on cite à l'assistance,
  /// et il se copie : personne ne recopie un UUID à la main.
  final String claim;

  Future<void> _copy(BuildContext context) async {
    await Clipboard.setData(ClipboardData(text: claim));

    if (!context.mounted) return;

    KoraToaster.show(context, context.l10n.colisClaimCopied);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;
    final corridor = [
      parcel.origin,
      parcel.destination,
    ].whereType<String>().join(' → ');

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
          Row(
            children: [
              const Icon(
                Icons.verified_rounded,
                size: 19,
                color: AppColors.success,
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  l10n.colisClaimOpened,
                  style: const TextStyle(
                    color: AppColors.success,
                    fontSize: 13,
                    fontWeight: FontWeight.w900,
                  ),
                ),
              ),
            ],
          ),
          // Le numéro du dossier : c'est lui qu'on cite à
          // l'assistance, et il se lit avant l'explication. Celui du
          // serveur est un UUID — trop long pour être recopié, il
          // s'affiche en entier et se copie d'un geste.
          const SizedBox(height: 8),
          Text(
            l10n.colisClaimReference.toUpperCase(),
            style: AppTextStyles.eyebrow(koraColors.textMuted),
          ),
          const SizedBox(height: 3),
          Row(
            children: [
              Expanded(
                child: SelectableText(
                  claim,
                  style: TextStyle(
                    color: context.koraTitleColor,
                    fontSize: 13,
                    height: 1.3,
                    fontWeight: FontWeight.w900,
                    fontFeatures: const [FontFeature.tabularFigures()],
                  ),
                ),
              ),
              const SizedBox(width: 8),
              IconButton(
                onPressed: () => unawaited(_copy(context)),
                icon: const Icon(Icons.copy_rounded, size: 18),
                color: context.koraTitleColor,
                tooltip: l10n.colisClaimReference,
                visualDensity: VisualDensity.compact,
              ),
            ],
          ),
          const SizedBox(height: 9),
          Text(
            l10n.colisClaimOpenedText(corridor),
            style: TextStyle(
              color: koraColors.textMuted,
              fontSize: 12,
              height: 1.45,
            ),
          ),
          if (parcel.senderName case final sender?) ...[
            const SizedBox(height: 6),
            Text(
              l10n.colisClaimContact(sender),
              style: AppTextStyles.caption(koraColors.textMuted),
            ),
          ],
        ],
      ),
    );
  }
}

/// L'assistance dédiée aux réclamations.
class _ClaimsSupport extends StatelessWidget {
  const _ClaimsSupport();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final koraColors = context.koraColors;

    return Row(
      children: [
        Icon(
          Icons.support_agent_rounded,
          size: 17,
          color: koraColors.textMuted,
        ),
        const SizedBox(width: 9),
        Expanded(
          child: Text(
            l10n.colisClaimsSupport,
            style: AppTextStyles.caption(koraColors.textMuted),
          ),
        ),
        Text(
          kColisSupportPhone,
          style: TextStyle(
            color: context.koraTitleColor,
            fontSize: 12,
            fontWeight: FontWeight.w900,
          ),
        ),
      ],
    );
  }
}
