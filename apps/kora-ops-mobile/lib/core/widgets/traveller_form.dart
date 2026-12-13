import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../features/vente_guichet/domain/entities/phone_country.dart';
import '../utils/phone_number.dart';
import 'phone_country_picker.dart';

/// Type de pièce d'identité présentée à la frontière. `wire` est la valeur
/// attendue par le serveur (mêmes codes que l'app passager).
enum TravellerDocType {
  nationalId('national_id', 'Carte d’identité'),
  biometricCard('biometric_card', 'Carte biométrique'),
  passport('passport', 'Passeport'),
  consularCard('consular_card', 'Carte consulaire');

  const TravellerDocType(this.wire, this.label);

  final String wire;
  final String label;
}

/// Identité saisie pour un voyageur, remontée par [TravellerForm].
class TravellerEntry {
  const TravellerEntry({
    required this.firstName,
    required this.lastName,
    required this.phone,
    required this.seatCode,
    this.email,
    this.docType,
    this.documentNumber,
    this.nationalityCode,
    this.nationalityName,
    this.birthDate,
    this.yellowFeverVaccinated = false,
  });

  final String firstName;
  final String lastName;

  /// Numéro complet, indicatif compris (« +229 0190000000 »).
  final String phone;

  final String seatCode;
  final String? email;
  final TravellerDocType? docType;
  final String? documentNumber;
  final String? nationalityCode;
  final String? nationalityName;
  final DateTime? birthDate;
  final bool yellowFeverVaccinated;

  String get fullName => '$firstName $lastName';
}

/// Formulaire d'identité des voyageurs, **porté de l'app passager** et
/// partagé par la vente guichet et la vente à bord : un bloc par place, le
/// formulaire se choisissant tout seul (intérieur ↔ international), indicatif
/// et nationalité via la liste complète des pays, et une case de
/// confirmation d'exactitude à la fin.
class TravellerForm extends StatefulWidget {
  const TravellerForm({
    super.key,
    required this.seatLabels,
    required this.international,
    required this.onBack,
    required this.onSubmit,
    this.submitLabel = 'Enregistrer et continuer',
    this.errorMessage,
    this.isSubmitting = false,
    this.initialEntries = const <TravellerEntry>[],
  });

  /// Une étiquette de siège par voyageur (« 5A »).
  final List<String> seatLabels;

  /// Le trajet franchit une frontière : pièce d'identité, nationalité,
  /// naissance et déclaration de vaccination apparaissent.
  final bool international;

  final VoidCallback onBack;
  final void Function(List<TravellerEntry> travellers) onSubmit;
  final String submitLabel;

  /// Message d'erreur serveur à afficher en tête, le cas échéant.
  final String? errorMessage;

  /// Le serveur traite la saisie : le bouton tourne et ne réagit plus.
  final bool isSubmitting;

  /// Saisie déjà faite (retour depuis l'étape suivante), par siège : le
  /// formulaire repart rempli au lieu de tout faire retaper.
  final List<TravellerEntry> initialEntries;

  @override
  State<TravellerForm> createState() => _TravellerFormState();
}

class _TravellerFormState extends State<TravellerForm> {
  late final List<_PassengerFields> _fields;
  bool _accuracy = false;
  bool _showErrors = false;

  @override
  void initState() {
    super.initState();
    _fields = <_PassengerFields>[
      for (int i = 0; i < widget.seatLabels.length; i++)
        _PassengerFields(index: i)..fill(_initialFor(widget.seatLabels[i])),
    ];
    // Une saisie reprise a déjà été confirmée exacte.
    _accuracy = widget.initialEntries.isNotEmpty;
  }

  TravellerEntry? _initialFor(String seatLabel) {
    for (final TravellerEntry entry in widget.initialEntries) {
      if (entry.seatCode == seatLabel) return entry;
    }

    return null;
  }

  @override
  void dispose() {
    for (final _PassengerFields f in _fields) {
      f.dispose();
    }
    super.dispose();
  }

  void _onChanged() {
    if (_showErrors) setState(() {});
  }

  void _submit() {
    final bool international = widget.international;
    final bool fieldsValid = _fields.every(
      (_PassengerFields f) => f.errors(international).isEmpty,
    );
    if (!fieldsValid || !_accuracy) {
      setState(() => _showErrors = true);
      return;
    }

    final List<TravellerEntry> travellers = <TravellerEntry>[
      for (int i = 0; i < _fields.length; i++)
        _fields[i].toEntry(widget.seatLabels[i], international: international),
    ];
    widget.onSubmit(travellers);
  }

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final bool international = widget.international;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        if (widget.errorMessage != null) ...<Widget>[
          _ErrorNote(message: widget.errorMessage!),
          const SizedBox(height: AppSpacing.sm),
        ],
        Text(
          international ? 'Identités internationales' : 'Qui voyage ?',
          style: AppTextStyles.heading2(koraColors.textPrimary),
        ),
        const SizedBox(height: 2),
        Text(
          international
              ? 'Ces informations servent au manifeste de frontière.'
              : 'Ces informations seront associées uniquement à ce billet.',
          style: AppTextStyles.caption(koraColors.textMuted),
        ),
        const SizedBox(height: AppSpacing.md),
        Expanded(
          child: SingleChildScrollView(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: <Widget>[
                for (int i = 0; i < _fields.length; i++) ...<Widget>[
                  _PassengerCard(
                    fields: _fields[i],
                    seatLabel: widget.seatLabels[i],
                    international: international,
                    showErrors: _showErrors,
                    onChanged: _onChanged,
                  ),
                  const SizedBox(height: AppSpacing.md),
                ],
                _CheckRow(
                  value: _accuracy,
                  label: 'Je confirme l’exactitude des informations saisies.',
                  errorText: _showErrors && !_accuracy
                      ? 'Cochez la case de confirmation pour continuer.'
                      : null,
                  onChanged: (bool value) => setState(() => _accuracy = value),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: AppSpacing.sm),
        Row(
          children: <Widget>[
            Expanded(
              child: KoraButton(
                label: 'Retour',
                variant: KoraButtonVariant.ghost,
                onPressed: widget.isSubmitting ? null : widget.onBack,
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              flex: 2,
              child: KoraButton(
                label: widget.submitLabel,
                isLoading: widget.isSubmitting,
                onPressed: widget.isSubmitting ? null : _submit,
              ),
            ),
          ],
        ),
      ],
    );
  }
}

class _PassengerFields {
  _PassengerFields({required this.index});

  final int index;
  final TextEditingController firstName = TextEditingController();
  final TextEditingController lastName = TextEditingController();
  final TextEditingController phone = TextEditingController();
  final TextEditingController email = TextEditingController();
  final TextEditingController documentNumber = TextEditingController();

  PhoneCountry country = PhoneCountry.benin;
  TravellerDocType? docType;
  NationalityChoice? nationality;
  DateTime? birthDate;
  bool yellowFeverVaccinated = false;

  /// Reprend une saisie déjà faite ; le numéro est rangé
  /// « +229 0190000000 », on en retrouve le pays par l'indicatif.
  void fill(TravellerEntry? entry) {
    if (entry == null) return;
    firstName.text = entry.firstName;
    lastName.text = entry.lastName;
    email.text = entry.email ?? '';
    documentNumber.text = entry.documentNumber ?? '';
    docType = entry.docType;
    birthDate = entry.birthDate;
    yellowFeverVaccinated = entry.yellowFeverVaccinated;
    if (entry.nationalityCode != null) {
      nationality = NationalityChoice(
        code: entry.nationalityCode!,
        name: entry.nationalityName ?? entry.nationalityCode!,
      );
    }

    final String raw = entry.phone.trim();
    for (final PhoneCountry candidate in PhoneCountry.all) {
      if (raw.startsWith('${candidate.code} ')) {
        country = candidate;
        phone.text = raw.substring(candidate.code.length + 1).trim();
        return;
      }
    }
    phone.text = raw;
  }

  void dispose() {
    firstName.dispose();
    lastName.dispose();
    phone.dispose();
    email.dispose();
    documentNumber.dispose();
  }

  Map<String, String> errors(bool international) {
    final Map<String, String> out = <String, String>{};
    if (firstName.text.trim().isEmpty) out['firstName'] = 'Prénom requis';
    if (lastName.text.trim().isEmpty) out['lastName'] = 'Nom requis';

    final PhoneIssue? issue = PhoneNumberInput.validate(phone.text, country);
    if (issue != null) {
      out['phone'] = switch (issue) {
        PhoneIssue.missing => 'Téléphone requis',
        PhoneIssue.wrongPrefix =>
          'Le numéro commence par ${country.prefix} au ${country.name}.',
        PhoneIssue.tooShort => 'Numéro incomplet',
      };
    }
    // Pièce, nationalité, naissance : facultatives (revue Kora).
    return out;
  }

  TravellerEntry toEntry(String seatCode, {required bool international}) {
    return TravellerEntry(
      firstName: firstName.text.trim(),
      lastName: lastName.text.trim(),
      phone: '${country.code} ${phone.text.trim()}',
      seatCode: seatCode,
      email: !international && email.text.trim().isNotEmpty
          ? email.text.trim()
          : null,
      docType: international ? docType : null,
      documentNumber: international && documentNumber.text.trim().isNotEmpty
          ? documentNumber.text.trim()
          : null,
      nationalityCode: international ? nationality?.code : null,
      nationalityName: international ? nationality?.name : null,
      birthDate: international ? birthDate : null,
      yellowFeverVaccinated: international && yellowFeverVaccinated,
    );
  }
}

class _PassengerCard extends StatelessWidget {
  const _PassengerCard({
    required this.fields,
    required this.seatLabel,
    required this.international,
    required this.showErrors,
    required this.onChanged,
  });

  final _PassengerFields fields;
  final String seatLabel;
  final bool international;
  final bool showErrors;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final Map<String, String> errors = showErrors
        ? fields.errors(international)
        : const <String, String>{};

    return KoraCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: <Widget>[
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: <Widget>[
              Text(
                'Passager ${fields.index + 1}',
                style: AppTextStyles.eyebrow(koraColors.textMuted),
              ),
              _SeatBadge(label: seatLabel),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          KoraInput(
            label: 'Prénom *',
            controller: fields.firstName,
            errorText: errors['firstName'],
            onChanged: (_) => onChanged(),
          ),
          const SizedBox(height: AppSpacing.md),
          KoraInput(
            label: 'Nom *',
            controller: fields.lastName,
            errorText: errors['lastName'],
            onChanged: (_) => onChanged(),
          ),
          const SizedBox(height: AppSpacing.md),
          _PhoneField(
            country: fields.country,
            controller: fields.phone,
            errorText: errors['phone'],
            onCountry: (PhoneCountry value) {
              fields.phone.text = PhoneNumberInput.rebase(
                fields.phone.text,
                from: fields.country,
                to: value,
              );
              fields.country = value;
              onChanged();
            },
            onChanged: onChanged,
          ),
          const SizedBox(height: AppSpacing.md),
          if (!international)
            KoraInput(
              label: 'E-mail (optionnel)',
              controller: fields.email,
              keyboardType: TextInputType.emailAddress,
              onChanged: (_) => onChanged(),
            )
          else ...<Widget>[
            _DocumentTypeField(fields: fields, onChanged: onChanged),
            const SizedBox(height: AppSpacing.md),
            KoraInput(
              label: 'Numéro du document (facultatif)',
              controller: fields.documentNumber,
              onChanged: (_) => onChanged(),
            ),
            const SizedBox(height: AppSpacing.md),
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Expanded(
                  child: _NationalityField(
                    fields: fields,
                    onChanged: onChanged,
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: _BirthDateField(fields: fields, onChanged: onChanged),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            _CheckRow(
              value: fields.yellowFeverVaccinated,
              label: 'Vacciné contre la fièvre jaune',
              onChanged: (bool value) {
                fields.yellowFeverVaccinated = value;
                onChanged();
              },
            ),
          ],
        ],
      ),
    );
  }
}

class _SeatBadge extends StatelessWidget {
  const _SeatBadge({required this.label});

  final String label;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
      decoration: BoxDecoration(
        color: AppColors.gold,
        borderRadius: BorderRadius.circular(AppRadius.pill),
      ),
      child: Text(
        'Place $label',
        style: AppTextStyles.caption(
          AppColors.kora,
        ).copyWith(fontWeight: FontWeight.w800),
      ),
    );
  }
}

class _PhoneField extends StatelessWidget {
  const _PhoneField({
    required this.country,
    required this.controller,
    required this.onCountry,
    required this.onChanged,
    this.errorText,
  });

  final PhoneCountry country;
  final TextEditingController controller;
  final ValueChanged<PhoneCountry> onCountry;
  final VoidCallback onChanged;
  final String? errorText;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          'Téléphone *',
          style: AppTextStyles.caption(
            koraColors.textMuted,
          ).copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 6),
        Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: <Widget>[
            InkWell(
              onTap: () async {
                final PhoneCountry? chosen = await pickPhoneCountry(context);
                if (chosen != null) onCountry(chosen);
              },
              borderRadius: BorderRadius.circular(AppRadius.input),
              child: Container(
                height: 52,
                padding: const EdgeInsets.symmetric(horizontal: 12),
                decoration: BoxDecoration(
                  color: koraColors.surface,
                  borderRadius: BorderRadius.circular(AppRadius.input),
                  border: Border.all(color: koraColors.line),
                ),
                child: Row(
                  children: <Widget>[
                    Text(country.flag, style: const TextStyle(fontSize: 20)),
                    const SizedBox(width: 6),
                    Text(
                      country.code,
                      style: AppTextStyles.body(
                        koraColors.textPrimary,
                      ).copyWith(fontWeight: FontWeight.w800),
                    ),
                    const Icon(Icons.arrow_drop_down_rounded),
                  ],
                ),
              ),
            ),
            const SizedBox(width: AppSpacing.sm),
            Expanded(
              child: KoraInput(
                hint: country.example,
                controller: controller,
                keyboardType: TextInputType.phone,
                inputFormatters: <TextInputFormatter>[
                  FilteringTextInputFormatter.allow(RegExp(r'[0-9 ]')),
                ],
                errorText: errorText,
                onChanged: (_) => onChanged(),
              ),
            ),
          ],
        ),
      ],
    );
  }
}

class _DocumentTypeField extends StatelessWidget {
  const _DocumentTypeField({required this.fields, required this.onChanged});

  final _PassengerFields fields;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          'Type de document (facultatif)',
          style: AppTextStyles.caption(
            koraColors.textMuted,
          ).copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 6),
        Wrap(
          spacing: AppSpacing.sm,
          runSpacing: AppSpacing.sm,
          children: <Widget>[
            for (final TravellerDocType type in TravellerDocType.values)
              _Chip(
                label: type.label,
                selected: fields.docType == type,
                onTap: () {
                  fields.docType = fields.docType == type ? null : type;
                  onChanged();
                },
              ),
          ],
        ),
      ],
    );
  }
}

class _Chip extends StatelessWidget {
  const _Chip({
    required this.label,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(AppRadius.pill),
      child: Container(
        padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 9),
        decoration: BoxDecoration(
          color: selected ? AppColors.kora : koraColors.surface,
          borderRadius: BorderRadius.circular(AppRadius.pill),
          border: Border.all(
            color: selected ? AppColors.kora : koraColors.line,
          ),
        ),
        child: Text(
          label,
          style: AppTextStyles.caption(
            selected ? AppColors.white : koraColors.textPrimary,
          ).copyWith(fontWeight: FontWeight.w700),
        ),
      ),
    );
  }
}

class _NationalityField extends StatelessWidget {
  const _NationalityField({required this.fields, required this.onChanged});

  final _PassengerFields fields;
  final VoidCallback onChanged;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final NationalityChoice? value = fields.nationality;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          'Nationalité',
          style: AppTextStyles.caption(
            koraColors.textMuted,
          ).copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 6),
        InkWell(
          onTap: () async {
            final NationalityChoice? chosen = await pickNationality(context);
            if (chosen != null) {
              fields.nationality = chosen;
              onChanged();
            }
          },
          borderRadius: BorderRadius.circular(AppRadius.input),
          child: Container(
            height: 52,
            padding: const EdgeInsets.symmetric(horizontal: 12),
            decoration: BoxDecoration(
              color: koraColors.surface,
              borderRadius: BorderRadius.circular(AppRadius.input),
              border: Border.all(color: koraColors.line),
            ),
            child: Row(
              children: <Widget>[
                Expanded(
                  child: Text(
                    value?.name ?? 'Choisir',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: AppTextStyles.caption(
                      value == null
                          ? koraColors.textMuted
                          : koraColors.textPrimary,
                    ).copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
                Icon(
                  Icons.arrow_drop_down_rounded,
                  color: koraColors.textMuted,
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class _BirthDateField extends StatelessWidget {
  const _BirthDateField({required this.fields, required this.onChanged});

  final _PassengerFields fields;
  final VoidCallback onChanged;

  static const List<String> _months = <String>[
    'janv.',
    'févr.',
    'mars',
    'avr.',
    'mai',
    'juin',
    'juil.',
    'août',
    'sept.',
    'oct.',
    'nov.',
    'déc.',
  ];

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;
    final DateTime? value = fields.birthDate;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Text(
          'Naissance (facultatif)',
          style: AppTextStyles.caption(
            koraColors.textMuted,
          ).copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 6),
        InkWell(
          onTap: () async {
            final DateTime now = DateTime.now();
            final DateTime? picked = await showDatePicker(
              context: context,
              initialDate: value ?? DateTime(now.year - 25),
              firstDate: DateTime(1920),
              lastDate: now,
            );
            if (picked != null) {
              fields.birthDate = picked;
              onChanged();
            }
          },
          borderRadius: BorderRadius.circular(AppRadius.input),
          child: Container(
            height: 52,
            padding: const EdgeInsets.symmetric(horizontal: 12),
            decoration: BoxDecoration(
              color: koraColors.surface,
              borderRadius: BorderRadius.circular(AppRadius.input),
              border: Border.all(color: koraColors.line),
            ),
            child: Row(
              children: <Widget>[
                Icon(
                  Icons.event_rounded,
                  size: 18,
                  color: koraColors.textMuted,
                ),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    value == null
                        ? 'Choisir'
                        : '${value.day} ${_months[value.month - 1]} ${value.year}',
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: AppTextStyles.caption(
                      value == null
                          ? koraColors.textMuted
                          : koraColors.textPrimary,
                    ).copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class _CheckRow extends StatelessWidget {
  const _CheckRow({
    required this.value,
    required this.label,
    required this.onChanged,
    this.errorText,
  });

  final bool value;
  final String label;
  final ValueChanged<bool> onChanged;
  final String? errorText;

  @override
  Widget build(BuildContext context) {
    final KoraColors koraColors = context.koraColors;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        InkWell(
          onTap: () => onChanged(!value),
          borderRadius: BorderRadius.circular(AppRadius.sm),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: <Widget>[
              Container(
                width: 22,
                height: 22,
                decoration: BoxDecoration(
                  color: value ? AppColors.kora : koraColors.surface,
                  borderRadius: BorderRadius.circular(6),
                  border: Border.all(
                    color: value ? AppColors.kora : koraColors.line,
                    width: 2,
                  ),
                ),
                child: value
                    ? const Icon(
                        Icons.check_rounded,
                        size: 16,
                        color: AppColors.white,
                      )
                    : null,
              ),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  label,
                  style: AppTextStyles.body(koraColors.textPrimary),
                ),
              ),
            ],
          ),
        ),
        if (errorText != null) ...<Widget>[
          const SizedBox(height: 4),
          Text(errorText!, style: AppTextStyles.caption(AppColors.danger)),
        ],
      ],
    );
  }
}

class _ErrorNote extends StatelessWidget {
  const _ErrorNote({required this.message});

  final String message;

  @override
  Widget build(BuildContext context) {
    return KoraCard(
      variant: KoraCardVariant.mist,
      child: Row(
        children: <Widget>[
          const Icon(
            Icons.error_outline_rounded,
            color: AppColors.danger,
            size: 18,
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Text(
              message,
              style: AppTextStyles.caption(AppColors.danger),
            ),
          ),
        ],
      ),
    );
  }
}
