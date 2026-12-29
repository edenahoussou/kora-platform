import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../../caisse/domain/entities/cash_session.dart';
import '../../domain/entities/guichet_payment.dart';

/// Encaissement au comptoir, comme au guichet web : le client paie devant
/// le convoyeur, **en espèces** (montant reçu, monnaie à rendre) ou **par
/// Mobile Money** sur un compte de l'agence (référence de la transaction).
/// L'argent entre dans la caisse ouverte du convoyeur.
///
/// Le widget remonte à chaque saisie le paiement prêt à envoyer, ou `null`
/// tant qu'il manque quelque chose.
class GuichetComptoirSection extends StatefulWidget {
  const GuichetComptoirSection({
    required this.totalAmount,
    required this.currency,
    required this.accounts,
    required this.enabled,
    required this.onChanged,
    this.payerName = '',
    this.payerPhone = '',
    super.key,
  });

  final int totalAmount;
  final String currency;

  /// Comptes Mobile Money de la caisse ouverte.
  final List<CashAccount> accounts;
  final bool enabled;
  final ValueChanged<CounterPayment?> onChanged;

  /// Pré-remplis avec le premier voyageur, d'ordinaire le payeur.
  final String payerName;
  final String payerPhone;

  @override
  State<GuichetComptoirSection> createState() => _GuichetComptoirSectionState();
}

class _GuichetComptoirSectionState extends State<GuichetComptoirSection> {
  bool _cash = true;
  late final TextEditingController _received = TextEditingController();
  late final TextEditingController _payerName = TextEditingController(
    text: widget.payerName,
  );
  late final TextEditingController _phone = TextEditingController(
    text: widget.payerPhone,
  );
  final TextEditingController _reference = TextEditingController();
  String? _accountUuid;
  bool _verified = false;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addPostFrameCallback((_) => _notify());
  }

  @override
  void dispose() {
    _received.dispose();
    _payerName.dispose();
    _phone.dispose();
    _reference.dispose();
    super.dispose();
  }

  CashAccount? get _account {
    for (final CashAccount a in widget.accounts) {
      if (a.uuid == _accountUuid) return a;
    }

    return widget.accounts.length == 1 ? widget.accounts.single : null;
  }

  int? get _receivedAmount => int.tryParse(_received.text.trim());

  CounterPayment? get _payment {
    if (_cash) {
      final int? received = _receivedAmount;
      if (received == null || received < widget.totalAmount) return null;
      if (_payerName.text.trim().isEmpty) return null;

      return CashCounterPayment(
        receivedAmount: received,
        payerName: _payerName.text.trim(),
      );
    }

    final CashAccount? account = _account;
    final int digits = _phone.text.replaceAll(RegExp(r'\D'), '').length;
    if (account == null ||
        digits < 8 ||
        _reference.text.trim().isEmpty ||
        !_verified) {
      return null;
    }

    return MobileMoneyCounterPayment(
      accountUuid: account.uuid,
      network: account.network,
      payerPhone: _phone.text.trim(),
      providerReference: _reference.text.trim(),
    );
  }

  void _notify() {
    if (!mounted) return;
    setState(() {});
    widget.onChanged(_payment);
  }

  String _money(int amount) {
    final String s = amount.abs().toString();
    final StringBuffer out = StringBuffer(amount < 0 ? '-' : '');
    for (int i = 0; i < s.length; i++) {
      if (i > 0 && (s.length - i) % 3 == 0) out.write(' ');
      out.write(s[i]);
    }

    return '$out ${widget.currency}';
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;
    final int? received = _receivedAmount;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Text(
          'Comment le voyageur paie-t-il ?',
          style: AppTextStyles.titleMedium(
            colors.textPrimary,
          ).copyWith(fontWeight: FontWeight.w800),
        ),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: <Widget>[
            Expanded(
              child: _MethodChip(
                label: 'Espèces',
                icon: Icons.payments_rounded,
                selected: _cash,
                onTap: widget.enabled
                    ? () {
                        _cash = true;
                        _notify();
                      }
                    : null,
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: _MethodChip(
                label: 'Mobile Money',
                icon: Icons.smartphone_rounded,
                selected: !_cash,
                onTap: widget.enabled
                    ? () {
                        _cash = false;
                        _notify();
                      }
                    : null,
              ),
            ),
          ],
        ),
        const SizedBox(height: AppSpacing.md),
        if (_cash) ...<Widget>[
          _Field(
            label: 'Montant reçu du client',
            child: KoraInput(
              hint: _money(widget.totalAmount),
              controller: _received,
              keyboardType: TextInputType.number,
              inputFormatters: <TextInputFormatter>[
                FilteringTextInputFormatter.digitsOnly,
                LengthLimitingTextInputFormatter(9),
              ],
              prefixIcon: Icons.payments_rounded,
              enabled: widget.enabled,
              onChanged: (_) => _notify(),
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          Wrap(
            spacing: AppSpacing.sm,
            runSpacing: AppSpacing.sm,
            children: <Widget>[
              for (final int amount in _quickAmounts(widget.totalAmount))
                ActionChip(
                  label: Text(
                    amount == widget.totalAmount
                        ? 'Montant exact'
                        : _money(amount),
                  ),
                  onPressed: widget.enabled
                      ? () {
                          _received.text = '$amount';
                          _notify();
                        }
                      : null,
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          if (received != null)
            KoraCard(
              variant: KoraCardVariant.mist,
              child: Row(
                children: <Widget>[
                  Expanded(
                    child: Text(
                      received >= widget.totalAmount
                          ? 'Monnaie à rendre'
                          : 'Il manque',
                      style: AppTextStyles.body(colors.textMuted),
                    ),
                  ),
                  Text(
                    _money((received - widget.totalAmount).abs()),
                    style: AppTextStyles.titleMedium(
                      received >= widget.totalAmount
                          ? colors.textPrimary
                          : AppColors.danger,
                    ).copyWith(fontWeight: FontWeight.w800),
                  ),
                ],
              ),
            ),
          const SizedBox(height: AppSpacing.md),
          _Field(
            label: 'Nom du payeur',
            child: KoraInput(
              hint: 'Prénom et nom',
              controller: _payerName,
              prefixIcon: Icons.person_rounded,
              enabled: widget.enabled,
              onChanged: (_) => _notify(),
            ),
          ),
        ] else ...<Widget>[
          if (widget.accounts.isEmpty)
            Text(
              'Aucun compte Mobile Money n’est ouvert dans votre caisse : '
              'encaissez en espèces.',
              style: AppTextStyles.caption(AppColors.danger),
            )
          else ...<Widget>[
            Text(
              // Convoyeur : un réseau, pas un compte de l'agence.
              widget.accounts.every(
                    (CashAccount a) => CounterPayment.isNetworkOnly(a.uuid),
                  )
                  ? 'Réseau Mobile Money du payeur'
                  : 'Compte de l’agence crédité',
              style: AppTextStyles.caption(colors.textMuted),
            ),
            const SizedBox(height: AppSpacing.sm),
            for (final CashAccount account in widget.accounts) ...<Widget>[
              _AccountTile(
                account: account,
                selected: _account?.uuid == account.uuid,
                onTap: widget.enabled
                    ? () {
                        _accountUuid = account.uuid;
                        _notify();
                      }
                    : null,
              ),
              const SizedBox(height: AppSpacing.sm),
            ],
            const SizedBox(height: AppSpacing.sm),
            _Field(
              label: 'Numéro du payeur',
              child: KoraInput(
                hint: '+229 01 97 00 00 00',
                controller: _phone,
                keyboardType: TextInputType.phone,
                prefixIcon: Icons.smartphone_rounded,
                enabled: widget.enabled,
                onChanged: (_) => _notify(),
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            _Field(
              label: 'Référence de la transaction',
              child: KoraInput(
                hint: 'Lue sur le SMS de confirmation',
                controller: _reference,
                prefixIcon: Icons.tag_rounded,
                enabled: widget.enabled,
                onChanged: (_) => _notify(),
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            CheckboxListTile(
              value: _verified,
              contentPadding: EdgeInsets.zero,
              controlAffinity: ListTileControlAffinity.leading,
              onChanged: widget.enabled
                  ? (bool? v) {
                      _verified = v ?? false;
                      _notify();
                    }
                  : null,
              title: Text(
                'J’ai vu ${_money(widget.totalAmount)} arriver sur le compte '
                'de l’agence.',
                style: AppTextStyles.body(colors.textPrimary),
              ),
            ),
          ],
        ],
      ],
    );
  }

  /// Le montant exact, puis les billets ronds au-dessus.
  static List<int> _quickAmounts(int total) {
    final List<int> amounts = <int>[total];
    for (final int step in const <int>[1000, 5000, 10000]) {
      final int rounded = ((total + step - 1) ~/ step) * step;
      if (rounded > total && !amounts.contains(rounded)) amounts.add(rounded);
    }

    return amounts;
  }
}

class _Field extends StatelessWidget {
  const _Field({required this.label, required this.child});

  final String label;
  final Widget child;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          label,
          style: TextStyle(
            color: koraColors.textPrimary,
            fontSize: 13,
            fontWeight: FontWeight.w800,
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        child,
      ],
    );
  }
}

class _MethodChip extends StatelessWidget {
  const _MethodChip({
    required this.label,
    required this.icon,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final IconData icon;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    // Option choisie = pastille blanche (texte navy) ; option non choisie =
    // fond navy (texte blanc).
    final Color foreground = selected ? AppColors.kora : AppColors.white;

    return Semantics(
      button: true,
      selected: selected,
      child: Material(
        color: selected ? AppColors.white : AppColors.kora,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(12),
          side: BorderSide(
            color: selected ? context.koraColors.line : AppColors.kora,
          ),
        ),
        child: InkWell(
          onTap: onTap,
          customBorder: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(12),
          ),
          child: SizedBox(
            height: 48,
            child: Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: <Widget>[
                Icon(icon, size: 18, color: foreground),
                const SizedBox(width: 6),
                Text(
                  label,
                  style: TextStyle(
                    color: foreground,
                    fontSize: 13,
                    fontWeight: FontWeight.w800,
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

class _AccountTile extends StatelessWidget {
  const _AccountTile({
    required this.account,
    required this.selected,
    required this.onTap,
  });

  final CashAccount account;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors colors = context.koraColors;

    return Semantics(
      button: true,
      selected: selected,
      child: Material(
        color: AppColors.white,
        shape: RoundedRectangleBorder(
          borderRadius: BorderRadius.circular(14),
          side: BorderSide(
            color: selected ? AppColors.gold : colors.line,
            width: selected ? 2 : 1,
          ),
        ),
        child: InkWell(
          onTap: onTap,
          customBorder: RoundedRectangleBorder(
            borderRadius: BorderRadius.circular(14),
          ),
          child: Padding(
            padding: const EdgeInsets.all(AppSpacing.md),
            child: Row(
              children: <Widget>[
                Icon(
                  selected
                      ? Icons.radio_button_checked_rounded
                      : Icons.radio_button_off_rounded,
                  // Carte à fond blanc fixe : garder une teinte fixe, sinon
                  // l'icône non sélectionnée disparaît en mode sombre.
                  color: selected
                      ? AppColors.gold
                      : AppColors.kora.withValues(alpha: 0.45),
                ),
                const SizedBox(width: AppSpacing.md),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: <Widget>[
                      Text(
                        account.label,
                        // Fond blanc fixe : texte navy fixe, sinon invisible
                        // (blanc sur blanc) en mode sombre.
                        style: AppTextStyles.titleMedium(
                          AppColors.kora,
                        ).copyWith(fontWeight: FontWeight.w800),
                      ),
                      if (account.maskedIdentifier != null)
                        Text(
                          account.maskedIdentifier!,
                          style: AppTextStyles.caption(
                            AppColors.kora.withValues(alpha: 0.6),
                          ),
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
