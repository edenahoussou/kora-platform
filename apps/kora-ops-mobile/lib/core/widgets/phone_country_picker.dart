import 'dart:async';

import 'package:country_picker/country_picker.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter/material.dart';
import 'package:flutter_design_system/flutter_design_system.dart';

import '../../features/vente_guichet/domain/entities/phone_country.dart';

/// Sélecteurs d'indicatif téléphonique et de nationalité, **portés de l'app
/// passager** : liste complète des pays (paquet `country_picker`), avec les
/// corridors KORA épinglés en tête et l'habillage design-system. Partagés
/// par le formulaire voyageur du guichet et de la vente à bord.
///
/// Rend `null` si la feuille est refermée sans choix.
Future<PhoneCountry?> pickPhoneCountry(BuildContext context) {
  final Completer<PhoneCountry?> completer = Completer<PhoneCountry?>();

  showCountryPicker(
    context: context,
    showPhoneCode: true,
    useSafeArea: true,
    favorite: _corridors,
    countryListTheme: _listTheme(context),
    onSelect: (Country country) => completer.complete(
      PhoneCountry.beyond(
        code: '+${country.phoneCode}',
        flag: country.flagEmoji,
        name: country.displayNameNoCountryCode,
        example: country.example,
      ),
    ),
    onClosed: () {
      if (!completer.isCompleted) completer.complete(null);
    },
  );

  return completer.future;
}

/// Les pays desservis par KORA, épinglés en tête des deux feuilles.
const List<String> _corridors = <String>[
  'BJ',
  'TG',
  'NG',
  'NE',
  'BF',
  'CI',
  'GH',
  'SN',
  'ML',
];

/// Habillage KORA de la feuille du paquet, commun indicatif / nationalité.
CountryListThemeData _listTheme(BuildContext context) {
  final KoraColors koraColors = context.koraColors;

  return CountryListThemeData(
    backgroundColor: koraColors.surface,
    textStyle: AppTextStyles.body(koraColors.textPrimary),
    searchTextStyle: AppTextStyles.body(koraColors.textPrimary),
    borderRadius: const BorderRadius.vertical(top: Radius.circular(24)),
    inputDecoration: InputDecoration(
      hintText: MaterialLocalizations.of(context).searchFieldLabel,
      hintStyle: AppTextStyles.body(koraColors.textMuted),
      prefixIcon: Icon(Icons.search_rounded, color: koraColors.textMuted),
      border: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: BorderSide(color: koraColors.line),
      ),
      enabledBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: BorderSide(color: koraColors.line),
      ),
      focusedBorder: OutlineInputBorder(
        borderRadius: BorderRadius.circular(12),
        borderSide: const BorderSide(color: AppColors.gold),
      ),
    ),
  );
}

/// Le pays d'une nationalité déclarée (code ISO 3166-1 alpha-2 + nom).
class NationalityChoice {
  const NationalityChoice({required this.code, required this.name});

  /// Code ISO (`BJ`, `MA`) — exactement ce qu'attend le serveur.
  final String code;
  final String name;
}

/// Ouvre la liste complète des pays pour déclarer une nationalité.
///
/// Rend `null` si la feuille est refermée sans choix.
Future<NationalityChoice?> pickNationality(BuildContext context) {
  final Completer<NationalityChoice?> completer =
      Completer<NationalityChoice?>();

  showCountryPicker(
    context: context,
    useSafeArea: true,
    favorite: _corridors,
    countryListTheme: _listTheme(context),
    onSelect: (Country country) => completer.complete(
      NationalityChoice(
        code: country.countryCode,
        name: country.displayNameNoCountryCode,
      ),
    ),
    onClosed: () {
      if (!completer.isCompleted) completer.complete(null);
    },
  );

  return completer.future;
}

/// Le nom du pays d'un code ISO déjà enregistré (`BJ` → `Bénin`).
String nationalityName(BuildContext context, String code) {
  if (code.isEmpty) return '';

  return CountryLocalizations.of(context)?.countryName(countryCode: code) ??
      CountryService().findByCode(code)?.displayNameNoCountryCode ??
      code;
}

/// La liste des pays traduite, chargée sans faire attendre l'écran (le
/// délégué du paquet rend un `Future.value`, qui retarderait le lancement).
class SyncCountryLocalizationsDelegate
    extends LocalizationsDelegate<CountryLocalizations> {
  const SyncCountryLocalizationsDelegate();

  @override
  bool isSupported(Locale locale) =>
      CountryLocalizations.delegate.isSupported(locale);

  @override
  Future<CountryLocalizations> load(Locale locale) =>
      SynchronousFuture<CountryLocalizations>(CountryLocalizations(locale));

  @override
  bool shouldReload(SyncCountryLocalizationsDelegate old) => false;
}
