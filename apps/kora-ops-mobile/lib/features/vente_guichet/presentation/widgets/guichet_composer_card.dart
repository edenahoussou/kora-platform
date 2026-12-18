import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

import '../../../../app/router/app_routes.dart';
import '../../../../core/result/result.dart';
import '../../../../injection/injection.dart';
import '../../domain/entities/guichet_catalog.dart';
import '../../domain/repositories/guichet_sale_repository.dart';
import '../pages/vente_guichet_page.dart';
import 'guichet_city_picker.dart';
import 'guichet_date_picker_page.dart';
import 'guichet_passagers_picker_page.dart';
import 'guichet_search_card.dart';

/// Compositeur de vente de l'accueil : le convoyeur compose **directement**
/// un trajet (villes via modal, date et nombre de voyageurs via les pages
/// portées du passager), puis lance la recherche des départs.
///
/// L'habillage est délégué à [GuichetSearchCard], réplique fidèle de la
/// carte de recherche de l'accueil passager ; ce widget ne porte que l'état
/// composé et les callbacks (choix, inversion, recherche).
///
/// Pré-remplit les villes avec le trajet géré du jour quand il est connu —
/// le convoyeur vend le plus souvent sur sa propre ligne, mais reste libre
/// d'en composer un autre.
class GuichetComposerCard extends StatefulWidget {
  const GuichetComposerCard({this.managedRoute, super.key});

  /// Route du départ géré (« Tanguiéta → Cotonou »), pour pré-remplir.
  final String? managedRoute;

  @override
  State<GuichetComposerCard> createState() => _GuichetComposerCardState();
}

class _GuichetComposerCardState extends State<GuichetComposerCard> {
  List<GuichetCity> _cities = const <GuichetCity>[];
  GuichetCity? _origin;
  GuichetCity? _destination;
  late DateTime _date = _today();
  int _persons = 1;
  bool _roundTrip = false;
  DateTime? _returnDate;

  static DateTime _today() {
    final DateTime n = DateTime.now();
    return DateTime(n.year, n.month, n.day);
  }

  @override
  void initState() {
    super.initState();
    _loadCities();
  }

  Future<void> _loadCities() async {
    final Result<List<GuichetCity>> result =
        await getIt<GuichetSaleRepository>().cities();
    if (!mounted) return;
    result.when(
      onSuccess: (List<GuichetCity> cities) {
        setState(() {
          _cities = cities;
          _prefillFromManagedRoute();
        });
      },
      onFailure: (_) {},
    );
  }

  /// Pré-remplit les deux villes depuis la route gérée, si on les retrouve
  /// au catalogue (comparaison insensible à la casse et aux accents).
  void _prefillFromManagedRoute() {
    final String? route = widget.managedRoute;
    if (route == null || !route.contains('→')) return;
    final List<String> parts = route.split('→');
    if (parts.length < 2) return;
    _origin = _findCity(parts.first.trim());
    _destination = _findCity(parts.last.trim());
  }

  GuichetCity? _findCity(String name) {
    final String needle = _normalize(name);
    for (final GuichetCity city in _cities) {
      if (_normalize(city.name) == needle) return city;
    }
    return null;
  }

  static String _normalize(String s) {
    const Map<String, String> accents = <String, String>{
      'à': 'a',
      'â': 'a',
      'ä': 'a',
      'é': 'e',
      'è': 'e',
      'ê': 'e',
      'ë': 'e',
      'î': 'i',
      'ï': 'i',
      'ô': 'o',
      'ö': 'o',
      'ù': 'u',
      'û': 'u',
      'ü': 'u',
      'ç': 'c',
    };
    final StringBuffer out = StringBuffer();
    for (final String ch in s.toLowerCase().split('')) {
      out.write(accents[ch] ?? ch);
    }
    return out.toString().trim();
  }

  Future<void> _pickCity({required bool isOrigin}) async {
    final GuichetCity? chosen = await Navigator.of(context).push<GuichetCity>(
      MaterialPageRoute<GuichetCity>(
        builder: (_) => GuichetCityPicker(
          title: isOrigin ? 'D\u2019où part le voyageur ?' : 'Où va-t-il ?',
          cities: _cities,
          excluded: isOrigin ? _destination : _origin,
          selected: isOrigin ? _origin : _destination,
        ),
      ),
    );
    if (chosen == null || !mounted) return;
    setState(() {
      if (isOrigin) {
        _origin = chosen;
        if (_destination?.uuid == chosen.uuid) _destination = null;
      } else {
        _destination = chosen;
      }
    });
  }

  void _swap() {
    setState(() {
      final GuichetCity? tmp = _origin;
      _origin = _destination;
      _destination = tmp;
    });
  }

  Future<void> _pickDate() async {
    final DateTime? chosen = await Navigator.of(context).push<DateTime>(
      MaterialPageRoute<DateTime>(
        builder: (_) => GuichetDatePickerPage(selected: _date, today: _today()),
      ),
    );
    if (chosen == null || !mounted) return;
    setState(() {
      _date = chosen;
      // Un retour qui précéderait l'aller n'a pas de sens : on le recale.
      if (_returnDate != null && _returnDate!.isBefore(chosen)) {
        _returnDate = chosen;
      }
    });
  }

  Future<void> _pickReturnDate() async {
    final DateTime? chosen = await Navigator.of(context).push<DateTime>(
      MaterialPageRoute<DateTime>(
        builder: (_) => GuichetDatePickerPage(
          selected: _returnDate ?? _date,
          // Le retour se choisit à partir du jour de l'aller.
          today: _date,
          title: 'Quand rentre le voyageur ?',
        ),
      ),
    );
    if (chosen != null && mounted) setState(() => _returnDate = chosen);
  }

  void _setRoundTrip(bool value) {
    setState(() {
      _roundTrip = value;
      if (value) _returnDate ??= _date;
    });
  }

  Future<void> _pickPersons() async {
    final int? chosen = await Navigator.of(context).push<int>(
      MaterialPageRoute<int>(
        builder: (_) => GuichetPassagersPickerPage(selected: _persons),
      ),
    );
    if (chosen != null && mounted) setState(() => _persons = chosen);
  }

  bool get _ready =>
      _origin != null &&
      _destination != null &&
      _origin!.uuid != _destination!.uuid &&
      (!_roundTrip || _returnDate != null);

  void _search() {
    if (!_ready) return;
    context.push(
      AppRoutes.venteGuichet,
      extra: GuichetSaleArgs(
        criteria: GuichetSearchCriteria(
          origin: _origin,
          destination: _destination,
          date: _date,
          roundTrip: _roundTrip,
          returnDate: _roundTrip ? _returnDate : null,
        ),
        seatCount: _persons,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    return GuichetSearchCard(
      origin: _origin,
      destination: _destination,
      date: _date,
      passengers: _persons,
      onOriginTap: () => _pickCity(isOrigin: true),
      onDestinationTap: () => _pickCity(isOrigin: false),
      onSwapTap: _swap,
      onDateTap: _pickDate,
      onPassengersTap: _pickPersons,
      onSearch: _ready ? _search : null,
      roundTrip: _roundTrip,
      returnDate: _returnDate,
      onTripTypeChanged: _setRoundTrip,
      onReturnDateTap: _pickReturnDate,
    );
  }
}
