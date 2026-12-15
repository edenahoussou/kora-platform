import 'dart:async';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_bloc/flutter_bloc.dart';
import 'package:image_picker/image_picker.dart';

import '../../../../app/theme/app_colors.dart';
import '../../../../app/theme/app_radius.dart';
import '../../../../app/theme/app_spacing.dart';
import '../../../../app/theme/app_text_styles.dart';
import '../../../../app/theme/kora_colors.dart';
import '../../../../core/services/kora_dialogs.dart';
import '../../../../core/widgets/kora_button.dart';
import '../../../../core/widgets/main_app_bar.dart';
import '../../../../core/widgets/screen_header.dart';
import '../../domain/entities/cash_session.dart';
import '../caisse_format.dart';
import '../cubit/caisse_cubit.dart';

/// « Ma caisse » : ouvrir la caisse du jour, suivre ce qu'elle contient,
/// la fermer — comme la caisse du guichet web.
///
/// - **Ouverture** : un fond compté par compte (espèces et chaque Mobile
///   Money de l'agence), chacun prouvé par une photo prise à l'instant.
/// - **Ouverte** : fond, encaissements et montant attendu par compte.
/// - **Fermeture** : le montant réellement compté et sa photo ; l'écart
///   s'affiche avant l'envoi, puis l'agence valide.
class CaissePage extends StatefulWidget {
  const CaissePage({super.key, this.asTab = false});

  /// Onglet de la barre du bas (agence) : en-tête d'onglet, sans retour.
  final bool asTab;

  @override
  State<CaissePage> createState() => _CaissePageState();
}

class _CaissePageState extends State<CaissePage> {
  /// Le convoyeur a demandé à fermer : on montre le comptage.
  bool _closing = false;

  @override
  void initState() {
    super.initState();
    unawaited(context.read<CaisseCubit>().load());
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final CaisseState state = context.watch<CaisseCubit>().state;
    final CashSession? session = state.session;

    final Widget body;
    if (!state.loaded) {
      body = const Center(child: CircularProgressIndicator());
    } else if (state.overview == null) {
      body = _LoadError(
        message: state.errorMessage ?? 'Impossible de lire votre caisse.',
        onRetry: context.read<CaisseCubit>().load,
      );
    } else if (session != null && session.isOpen && _closing) {
      body = _ClosingForm(
        session: session,
        onCancel: () => setState(() => _closing = false),
        onClosed: () => setState(() => _closing = false),
      );
    } else if (session != null && session.isOpen) {
      body = _OpenSession(
        session: session,
        onClose: () => setState(() => _closing = true),
      );
    } else {
      body = _OpeningForm(overview: state.overview!, pending: session);
    }

    return Scaffold(
      backgroundColor: colors.background,
      appBar: widget.asTab
          ? const MainAppBar(eyebrow: 'Vente guichet', title: 'Ma caisse')
          : const ScreenHeader(eyebrow: 'Vente guichet', title: 'Ma caisse'),
      body: SafeArea(child: body),
    );
  }
}

class _LoadError extends StatelessWidget {
  const _LoadError({required this.message, required this.onRetry});

  final String message;
  final Future<void> Function() onRetry;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Padding(
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        mainAxisAlignment: MainAxisAlignment.center,
        children: <Widget>[
          Icon(Icons.point_of_sale_rounded, size: 48, color: colors.textMuted),
          const SizedBox(height: AppSpacing.md),
          Text(
            message,
            textAlign: TextAlign.center,
            style: AppTextStyles.body(colors.textMuted),
          ),
          const SizedBox(height: AppSpacing.lg),
          KoraButton(label: 'Réessayer', onPressed: onRetry),
        ],
      ),
    );
  }
}

/// Saisie d'un compte : montant, photo, commentaire.
class _LineDraft {
  _LineDraft({this.kind = CashLedgerKind.cash, this.account, this.ledger});

  final CashLedgerKind kind;
  final CashAccount? account;

  /// À la fermeture, le compte de la session.
  final CashLedger? ledger;

  final TextEditingController amount = TextEditingController();
  final TextEditingController comment = TextEditingController();
  CashEvidence? evidence;

  int? get value =>
      amount.text.trim().isEmpty ? null : int.tryParse(amount.text.trim());

  String get label => switch (kind) {
    CashLedgerKind.cash => 'Espèces',
    CashLedgerKind.mobileMoney => account?.label ?? 'Mobile Money',
  };

  void dispose() {
    amount.dispose();
    comment.dispose();
  }
}

/// Prend la photo à l'instant, appareil photo seulement : le serveur
/// refuse une image tirée de la galerie ou trop ancienne.
Future<CashEvidence?> _capture(BuildContext context) async {
  try {
    final XFile? file = await ImagePicker().pickImage(
      source: ImageSource.camera,
      imageQuality: 70,
      maxWidth: 1600,
      maxHeight: 1600,
    );
    if (file == null) return null;

    return CashEvidence(path: file.path, capturedAt: DateTime.now());
  } on PlatformException catch (error) {
    if (context.mounted) {
      await KoraDialogs.error(
        context,
        title: 'Photo impossible',
        description: error.code == 'camera_access_denied'
            ? 'Autorisez l’appareil photo dans les réglages du téléphone.'
            : (error.message ?? 'Impossible d’ouvrir l’appareil photo.'),
      );
    }

    return null;
  }
}

// ---------------------------------------------------------------------------
// Ouverture
// ---------------------------------------------------------------------------

class _OpeningForm extends StatefulWidget {
  const _OpeningForm({required this.overview, this.pending});

  final CashOverview overview;

  /// La caisse précédente, fermée et en attente de validation.
  final CashSession? pending;

  @override
  State<_OpeningForm> createState() => _OpeningFormState();
}

class _OpeningFormState extends State<_OpeningForm> {
  late final List<_LineDraft> _lines = <_LineDraft>[
    _LineDraft(),
    for (final CashAccount account in widget.overview.accounts)
      _LineDraft(kind: CashLedgerKind.mobileMoney, account: account),
  ];
  late String? _register = widget.overview.registers.length == 1
      ? widget.overview.registers.single.uuid
      : null;
  bool _showErrors = false;

  @override
  void dispose() {
    for (final _LineDraft line in _lines) {
      line.dispose();
    }
    super.dispose();
  }

  /// Pourquoi le serveur refuse l'ouverture, dit à l'agent plutôt qu'un
  /// bouton grisé sans explication.
  String? get _blockedReason {
    final CashOverview overview = widget.overview;
    if (!overview.available) {
      return 'La vente guichet du terminal n’est pas activée par '
          'l’exploitation. Contactez votre chef d’agence.';
    }
    if (overview.registers.isEmpty) {
      return 'Aucune caisse guichet ne vous est attribuée. Contactez votre '
          'chef d’agence.';
    }
    if (!overview.canOpen) {
      return 'Votre compte ne peut pas ouvrir de caisse pour le moment.';
    }

    return null;
  }

  bool get _valid =>
      (widget.overview.registers.length < 2 || _register != null) &&
      _lines.every((_LineDraft l) => l.value != null && l.evidence != null);

  Future<void> _submit() async {
    if (!_valid) {
      setState(() => _showErrors = true);
      return;
    }
    final CaisseCubit cubit = context.read<CaisseCubit>();
    final bool opened = await cubit.open(
      registerUuid: _register,
      lines: <CashOpeningLine>[
        for (final _LineDraft line in _lines)
          CashOpeningLine(
            kind: line.kind,
            account: line.account,
            openingBalance: line.value!,
            evidence: line.evidence!,
            comment: line.comment.text,
          ),
      ],
    );
    if (!mounted) return;
    if (opened) {
      await KoraDialogs.success(
        context,
        title: 'Caisse ouverte',
        description: 'Vous pouvez encaisser vos ventes guichet.',
      );
    } else {
      await KoraDialogs.error(
        context,
        title: 'Caisse non ouverte',
        description: cubit.state.errorMessage,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final CaisseState state = context.watch<CaisseCubit>().state;
    final CashSession? pending = widget.pending;

    return Column(
      children: <Widget>[
        Expanded(
          child: ListView(
            padding: const EdgeInsets.all(AppSpacing.md),
            children: <Widget>[
              if (pending != null && pending.isPendingApproval) ...<Widget>[
                _PendingCard(session: pending),
                const SizedBox(height: AppSpacing.lg),
              ],
              Text(
                'Ouvrir la caisse',
                style: AppTextStyles.heading2(colors.textPrimary),
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(
                'Comptez le fond de chaque compte et photographiez-le. Sans '
                'caisse ouverte, aucune vente guichet ne peut être encaissée.',
                style: AppTextStyles.body(colors.textMuted),
              ),
              if (widget.overview.registers.length > 1) ...<Widget>[
                const SizedBox(height: AppSpacing.md),
                DropdownButtonFormField<String>(
                  initialValue: _register,
                  decoration: InputDecoration(
                    labelText: 'Caisse',
                    errorText: _showErrors && _register == null
                        ? 'Choisissez la caisse à ouvrir.'
                        : null,
                  ),
                  items: <DropdownMenuItem<String>>[
                    for (final CashRegisterOption r
                        in widget.overview.registers)
                      DropdownMenuItem<String>(
                        value: r.uuid,
                        child: Text('${r.code} — ${r.label}'),
                      ),
                  ],
                  onChanged: (String? v) => setState(() => _register = v),
                ),
              ],
              const SizedBox(height: AppSpacing.md),
              for (final _LineDraft line in _lines) ...<Widget>[
                _LineCard(
                  draft: line,
                  amountLabel: 'Fond d’ouverture',
                  showErrors: _showErrors,
                  enabled: !state.isBusy,
                  onChanged: () => setState(() {}),
                ),
                const SizedBox(height: AppSpacing.md),
              ],
              if (widget.overview.accounts.isEmpty)
                Text(
                  'Aucun compte Mobile Money actif pour votre agence : seule '
                  'la caisse espèces sera ouverte.',
                  style: AppTextStyles.caption(colors.textMuted),
                ),
            ],
          ),
        ),
        if (_blockedReason case final String reason)
          Padding(
            padding: const EdgeInsets.fromLTRB(
              AppSpacing.md,
              AppSpacing.sm,
              AppSpacing.md,
              0,
            ),
            child: Text(
              reason,
              textAlign: TextAlign.center,
              style: AppTextStyles.caption(AppColors.danger),
            ),
          ),
        Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: KoraButton(
            label: 'Ouvrir la caisse',
            icon: Icons.lock_open_rounded,
            isLoading: state.busy == CaisseBusy.opening,
            onPressed: state.isBusy || _blockedReason != null
                ? null
                : _submit,
          ),
        ),
      ],
    );
  }
}

class _PendingCard extends StatelessWidget {
  const _PendingCard({required this.session});

  final CashSession session;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return _Panel(
      color: AppColors.warning,
      icon: Icons.hourglass_top_rounded,
      title: 'Caisse fermée, en attente de validation',
      children: <Widget>[
        if (session.submittedAt != null)
          Text(
            'Remise le ${caisseDateTime(session.submittedAt!)}.',
            style: AppTextStyles.body(colors.textMuted),
          ),
        const SizedBox(height: AppSpacing.sm),
        for (final CashLedger l in session.ledgers)
          _AmountRow(
            label: l.label,
            value: l.actualBalance == null
                ? '—'
                : caisseMoney(l.actualBalance!),
          ),
      ],
    );
  }
}

// ---------------------------------------------------------------------------
// Caisse ouverte
// ---------------------------------------------------------------------------

class _OpenSession extends StatelessWidget {
  const _OpenSession({required this.session, required this.onClose});

  final CashSession session;
  final VoidCallback onClose;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final bool stale = session.isStale(DateTime.now());

    return Column(
      children: <Widget>[
        Expanded(
          child: RefreshIndicator(
            onRefresh: context.read<CaisseCubit>().load,
            child: ListView(
              padding: const EdgeInsets.all(AppSpacing.md),
              children: <Widget>[
                _Panel(
                  color: stale ? AppColors.danger : AppColors.success,
                  icon: stale
                      ? Icons.warning_amber_rounded
                      : Icons.lock_open_rounded,
                  title: stale
                      ? 'Caisse d’un jour précédent'
                      : 'Caisse ouverte',
                  children: <Widget>[
                    Text(
                      stale
                          ? 'Fermez-la avant de vendre : une caisse se ferme '
                                'le jour même.'
                          : 'Ouverte le ${caisseDateTime(session.openedAt ?? session.businessDate)}'
                                '${session.registerLabel == null ? '' : ' · ${session.registerLabel}'}.',
                      style: AppTextStyles.body(colors.textMuted),
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    _AmountRow(
                      label: 'Espèces attendues',
                      value: caisseMoney(session.totalCash),
                      strong: true,
                    ),
                    _AmountRow(
                      label: 'Mobile Money attendu',
                      value: caisseMoney(session.totalMobileMoney),
                      strong: true,
                    ),
                  ],
                ),
                const SizedBox(height: AppSpacing.md),
                for (final CashLedger l in session.ledgers) ...<Widget>[
                  _Panel(
                    icon: l.kind == CashLedgerKind.cash
                        ? Icons.payments_rounded
                        : Icons.smartphone_rounded,
                    title: l.label,
                    children: <Widget>[
                      if (l.account?.maskedIdentifier != null)
                        Text(
                          l.account!.maskedIdentifier!,
                          style: AppTextStyles.caption(colors.textMuted),
                        ),
                      _AmountRow(
                        label: 'Fond',
                        value: caisseMoney(l.openingBalance),
                      ),
                      _AmountRow(
                        label: 'Encaissé',
                        value: caisseMoney(l.inflows),
                      ),
                      if (l.outflows > 0)
                        _AmountRow(
                          label: 'Sorties',
                          value: caisseMoney(l.outflows),
                        ),
                      _AmountRow(
                        label: 'Attendu',
                        value: caisseMoney(l.expectedBalance),
                        strong: true,
                      ),
                    ],
                  ),
                  const SizedBox(height: AppSpacing.md),
                ],
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: KoraButton(
            label: 'Fermer la caisse',
            icon: Icons.lock_rounded,
            variant: KoraButtonVariant.secondary,
            onPressed: onClose,
          ),
        ),
      ],
    );
  }
}

// ---------------------------------------------------------------------------
// Fermeture
// ---------------------------------------------------------------------------

class _ClosingForm extends StatefulWidget {
  const _ClosingForm({
    required this.session,
    required this.onCancel,
    required this.onClosed,
  });

  final CashSession session;
  final VoidCallback onCancel;
  final VoidCallback onClosed;

  @override
  State<_ClosingForm> createState() => _ClosingFormState();
}

class _ClosingFormState extends State<_ClosingForm> {
  late final List<_LineDraft> _lines = <_LineDraft>[
    for (final CashLedger l in widget.session.ledgers)
      _LineDraft(kind: l.kind, account: l.account, ledger: l),
  ];
  bool _showErrors = false;

  @override
  void dispose() {
    for (final _LineDraft line in _lines) {
      line.dispose();
    }
    super.dispose();
  }

  bool get _valid =>
      _lines.every((_LineDraft l) => l.value != null && l.evidence != null);

  int get _totalVariance => _lines.fold(
    0,
    (int sum, _LineDraft l) =>
        sum + ((l.value ?? 0) - (l.ledger?.expectedBalance ?? 0)),
  );

  Future<void> _submit() async {
    if (!_valid) {
      setState(() => _showErrors = true);
      return;
    }
    final int variance = _totalVariance;
    final bool confirmed = await KoraDialogs.confirm(
      context,
      title: 'Fermer la caisse ?',
      description: variance == 0
          ? 'Les montants comptés correspondent à ceux attendus. La caisse '
                'sera remise à l’agence pour validation.'
          : 'Écart total : ${caisseSignedMoney(variance)}. La caisse sera '
                'remise à l’agence, qui validera l’écart.',
      confirmLabel: 'Fermer',
    );
    if (!confirmed || !mounted) return;

    final CaisseCubit cubit = context.read<CaisseCubit>();
    final bool closed = await cubit.closeSession(<CashClosingLine>[
      for (final _LineDraft line in _lines)
        CashClosingLine(
          ledgerUuid: line.ledger!.uuid,
          actualBalance: line.value!,
          evidence: line.evidence!,
          comment: line.comment.text,
        ),
    ]);
    if (!mounted) return;
    if (closed) {
      widget.onClosed();
      await KoraDialogs.success(
        context,
        title: 'Caisse fermée',
        description: 'Elle attend maintenant la validation de l’agence.',
      );
    } else {
      await KoraDialogs.error(
        context,
        title: 'Caisse non fermée',
        description: cubit.state.errorMessage,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final CaisseState state = context.watch<CaisseCubit>().state;

    return Column(
      children: <Widget>[
        Expanded(
          child: ListView(
            padding: const EdgeInsets.all(AppSpacing.md),
            children: <Widget>[
              Text(
                'Fermer la caisse',
                style: AppTextStyles.heading2(colors.textPrimary),
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(
                'Comptez ce que contient chaque compte et photographiez-le. '
                'Expliquez tout écart en commentaire.',
                style: AppTextStyles.body(colors.textMuted),
              ),
              const SizedBox(height: AppSpacing.md),
              for (final _LineDraft line in _lines) ...<Widget>[
                _LineCard(
                  draft: line,
                  amountLabel: 'Montant compté',
                  expected: line.ledger?.expectedBalance,
                  showErrors: _showErrors,
                  enabled: !state.isBusy,
                  onChanged: () => setState(() {}),
                ),
                const SizedBox(height: AppSpacing.md),
              ],
            ],
          ),
        ),
        Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Row(
            children: <Widget>[
              Expanded(
                child: KoraButton(
                  label: 'Annuler',
                  variant: KoraButtonVariant.ghost,
                  onPressed: state.isBusy ? null : widget.onCancel,
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                flex: 2,
                child: KoraButton(
                  label: 'Fermer la caisse',
                  icon: Icons.lock_rounded,
                  isLoading: state.busy == CaisseBusy.closing,
                  onPressed: state.isBusy ? null : _submit,
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

// ---------------------------------------------------------------------------
// Briques communes
// ---------------------------------------------------------------------------

class _LineCard extends StatelessWidget {
  const _LineCard({
    required this.draft,
    required this.amountLabel,
    required this.showErrors,
    required this.enabled,
    required this.onChanged,
    this.expected,
  });

  final _LineDraft draft;
  final String amountLabel;
  final bool showErrors;
  final bool enabled;
  final VoidCallback onChanged;

  /// À la fermeture : ce que le compte devrait contenir.
  final int? expected;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final int? value = draft.value;
    final int? variance = expected == null || value == null
        ? null
        : value - expected!;

    return _Panel(
      icon: draft.kind == CashLedgerKind.cash
          ? Icons.payments_rounded
          : Icons.smartphone_rounded,
      title: draft.label,
      children: <Widget>[
        if (draft.account?.maskedIdentifier != null)
          Text(
            draft.account!.maskedIdentifier!,
            style: AppTextStyles.caption(colors.textMuted),
          ),
        if (expected != null)
          _AmountRow(label: 'Attendu', value: caisseMoney(expected!)),
        const SizedBox(height: AppSpacing.sm),
        TextField(
          controller: draft.amount,
          enabled: enabled,
          keyboardType: TextInputType.number,
          inputFormatters: <TextInputFormatter>[
            FilteringTextInputFormatter.digitsOnly,
            LengthLimitingTextInputFormatter(9),
          ],
          decoration: InputDecoration(
            labelText: amountLabel,
            suffixText: 'XOF',
            errorText: showErrors && value == null
                ? 'Saisissez le montant (0 si vide).'
                : null,
          ),
          onChanged: (_) => onChanged(),
        ),
        if (variance != null && variance != 0) ...<Widget>[
          const SizedBox(height: AppSpacing.xs),
          Text(
            'Écart : ${caisseSignedMoney(variance)}',
            style: AppTextStyles.caption(
              AppColors.danger,
            ).copyWith(fontWeight: FontWeight.w700),
          ),
        ],
        const SizedBox(height: AppSpacing.sm),
        _EvidenceTile(
          evidence: draft.evidence,
          missing: showErrors && draft.evidence == null,
          onCapture: !enabled
              ? null
              : () async {
                  final CashEvidence? evidence = await _capture(context);
                  if (evidence == null) return;
                  draft.evidence = evidence;
                  onChanged();
                },
        ),
        const SizedBox(height: AppSpacing.sm),
        TextField(
          controller: draft.comment,
          enabled: enabled,
          maxLength: 2000,
          maxLines: 2,
          minLines: 1,
          decoration: const InputDecoration(
            labelText: 'Commentaire — facultatif',
            counterText: '',
          ),
        ),
      ],
    );
  }
}

class _EvidenceTile extends StatelessWidget {
  const _EvidenceTile({
    required this.evidence,
    required this.missing,
    required this.onCapture,
  });

  final CashEvidence? evidence;
  final bool missing;
  final VoidCallback? onCapture;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final CashEvidence? current = evidence;

    return InkWell(
      onTap: onCapture,
      borderRadius: BorderRadius.circular(AppRadius.md),
      child: Container(
        padding: const EdgeInsets.all(AppSpacing.sm),
        decoration: BoxDecoration(
          color: colors.background,
          borderRadius: BorderRadius.circular(AppRadius.md),
          border: Border.all(
            color: missing ? AppColors.danger : colors.line,
            width: missing ? 1.5 : 1,
          ),
        ),
        child: Row(
          children: <Widget>[
            if (current == null)
              Container(
                width: 56,
                height: 56,
                decoration: BoxDecoration(
                  color: colors.surface,
                  borderRadius: BorderRadius.circular(AppRadius.sm),
                ),
                child: Icon(Icons.add_a_photo_rounded, color: colors.textMuted),
              )
            else
              ClipRRect(
                borderRadius: BorderRadius.circular(AppRadius.sm),
                child: Image.file(
                  File(current.path),
                  width: 56,
                  height: 56,
                  fit: BoxFit.cover,
                ),
              ),
            const SizedBox(width: AppSpacing.md),
            Expanded(
              child: Text(
                current == null
                    ? (missing
                          ? 'Photo obligatoire : photographiez le montant.'
                          : 'Photographier le montant compté')
                    : 'Photo prise à ${caisseTime(current.capturedAt)} — '
                          'toucher pour reprendre',
                style: AppTextStyles.body(
                  missing ? AppColors.danger : colors.textPrimary,
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _Panel extends StatelessWidget {
  const _Panel({
    required this.icon,
    required this.title,
    required this.children,
    this.color,
  });

  final IconData icon;
  final String title;
  final List<Widget> children;
  final Color? color;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final Color accent = color ?? AppColors.digital;

    return Container(
      padding: const EdgeInsets.all(AppSpacing.md),
      decoration: BoxDecoration(
        color: colors.surface,
        borderRadius: BorderRadius.circular(AppRadius.lg),
        border: Border.all(color: colors.line),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          Row(
            children: <Widget>[
              Icon(icon, color: accent, size: 22),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  title,
                  style: AppTextStyles.titleMedium(colors.textPrimary),
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          ...children,
        ],
      ),
    );
  }
}

class _AmountRow extends StatelessWidget {
  const _AmountRow({
    required this.label,
    required this.value,
    this.strong = false,
  });

  final String label;
  final String value;
  final bool strong;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final TextStyle style = AppTextStyles.body(colors.textPrimary);

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 3),
      child: Row(
        children: <Widget>[
          Expanded(
            child: Text(label, style: AppTextStyles.body(colors.textMuted)),
          ),
          Text(
            value,
            style: strong ? style.copyWith(fontWeight: FontWeight.w800) : style,
          ),
        ],
      ),
    );
  }
}
