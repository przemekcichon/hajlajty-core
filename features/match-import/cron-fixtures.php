<?php
/**
 * WP-Cron: cykliczny PEŁNY import fixtures (terminarz) — zautomatyzowany
 * odpowiednik ręcznego `wp hajlajty import --league --season`. Powód (P-k):
 * drabinka „Faza pucharowa" czyta obsadę boxów z realnych postów `mecz` + ich
 * taksonomii `druzyna`; drużyny lądują w fixture'ach dopiero po rozstrzygnięciu
 * grup/rund. Aktualizuje je WYŁĄCZNIE pełny import — a żaden cron go nie robił:
 * live-cron (cron.php) odświeża tylko mecze w OKNACH meczowych, standings-cron
 * tylko tabele. Bez tego eventu redaktor musiał co rano ręcznie odpalać CLI,
 * inaczej obsada par pucharowych „nie odświeżała się sama" (łamie #10 „dane
 * meczowe z automatu, nigdy z ręki").
 *
 * Cron ORKIESTRUJE, nie kopiuje: woła `hajlajty_import_collect_fixtures` +
 * `hajlajty_import_run_batch` (runner.php) — DOKŁADNIE tę samą logikę co
 * `wp hajlajty import --league --season`. Jedno źródło, kolejne wejście (spójne
 * z cli.php i cron.php: „jedno źródło, wiele wejść").
 *
 * Kadencja: harmonogram WBUDOWANY `daily`. Pełny import jest CIĘŻKI (lista
 * fixtures + po 3 zapytania szczegółów na rozegrany mecz), a obsada pucharowa
 * rozstrzyga się w DYSKRETNYCH momentach (koniec fazy grupowej / rundy) — którą
 * redaktor i tak odświeżał raz dziennie („co rano"). `daily` dokładnie zastępuje
 * ten nawyk; `hourly` pomnożyłby koszt API ~24× bez realnego zysku świeżości
 * (P-k: „przy zachowaniu budżetu API"; #8 — bez abstrakcji na zapas). Zmiana
 * kadencji = jedna stała. Spójne z team-stats-cron (też `daily`). PEWNA kadencja
 * na PROD wymaga systemowego crona bijącego `wp cron event run --due-now` — to
 * ops/deploy, nie kod (patrz docs/cron-produkcja.md; ten event obsługuje ten sam
 * systemowy cron co live-event, bez dodatkowej konfiguracji).
 *
 * Bramka budżetowa (wzorem standings/team-stats cron): odświeżamy WYŁĄCZNIE pary
 * (liga, sezon), które MAJĄ już zaimportowane mecze — świeża instalacja bez meczów
 * robi ZERO zapytań do API, a cron NIE zgaduje „bieżącego sezonu". Fixtures nie
 * mają markera meta „zaimportowano" (jak standings `standings_<sezon>`), więc
 * sygnałem „ta para była importowana" jest ISTNIENIE postów `mecz` z termami
 * `rozgrywki`+`sezon` — to naturalny odpowiednik gate'u i „gating na śledzone
 * ligi/sezony" z planu.
 *
 * Slice match-import jest właścicielem tego eventu (osobny plik od live-eventu
 * cron.php — inna kadencja, inna odpowiedzialność, ta sama funkcja slice'a).
 * Plik ładowany ZAWSZE (callback crona biega poza CLI) — bootstrap slice'a
 * glob-uje wszystkie *.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Nazwa zaplanowanego eventu pełnego importu fixtures. */
const HAJLAJTY_FIXTURES_CRON_HOOK = 'hajlajty_fixtures_import_tick';

/**
 * Idempotentna rejestracja eventu na `init` (guard `wp_next_scheduled` czyni to
 * tanim także dla wtyczki już aktywnej — activation hook by jej nie złapał).
 */
function hajlajty_fixtures_cron_ensure_event() {
	if ( ! wp_next_scheduled( HAJLAJTY_FIXTURES_CRON_HOOK ) ) {
		wp_schedule_event( time(), 'daily', HAJLAJTY_FIXTURES_CRON_HOOK );
	}
}
add_action( 'init', 'hajlajty_fixtures_cron_ensure_event' );

/**
 * Sprząta event przy deaktywacji wtyczki (bez sieroty w tabeli cronów).
 * HAJLAJTY_CORE_FILE definiuje bootstrap wtyczki.
 */
function hajlajty_fixtures_cron_clear_event() {
	wp_clear_scheduled_hook( HAJLAJTY_FIXTURES_CRON_HOOK );
}
if ( defined( 'HAJLAJTY_CORE_FILE' ) ) {
	register_deactivation_hook( HAJLAJTY_CORE_FILE, 'hajlajty_fixtures_cron_clear_event' );
}

/**
 * Pary (league_id, season) do pełnego importu: WYŁĄCZNIE te, które mają już
 * zaimportowane mecze (posty `mecz` z termami `rozgrywki`+`sezon`). To bramka
 * budżetowa i „gating na śledzone ligi/sezony": cron nie zgaduje sezonu, a świeża
 * instalacja bez meczów zwraca [] → zero zapytań do API.
 *
 * Sezon = NUMERYCZNA nazwa termu `sezon` (import tworzy je jako rok, np. „2026",
 * `hajlajty_import_ensure_season_term`); nienumeryczne (np. ręcznie utworzone
 * „2025/26") pomijamy — nie są sezonem api-football, więc `collect_fixtures` i tak
 * by ich nie użyło.
 *
 * @return array<int,array{league:int,season:int}> Pary do importu (może być pusta).
 */
function hajlajty_fixtures_scheduled_pairs() {
	$league_terms = get_terms(
		array(
			'taxonomy'   => 'rozgrywki',
			'hide_empty' => false,
			'fields'     => 'all',
		)
	);
	if ( is_wp_error( $league_terms ) || empty( $league_terms ) ) {
		return array(); // brak seedu „rozgrywki" — nic do importu.
	}

	$season_terms = get_terms(
		array(
			'taxonomy'   => 'sezon',
			'hide_empty' => false,
			'fields'     => 'all',
		)
	);
	if ( is_wp_error( $season_terms ) || empty( $season_terms ) ) {
		return array(); // brak sezonów — nie ma czego importować.
	}

	$pairs = array();
	foreach ( $league_terms as $league_term ) {
		$league_id = (int) get_term_meta( (int) $league_term->term_id, 'league_id', true );
		if ( $league_id <= 0 ) {
			continue; // term bez league_id (np. utworzony ręcznie) — pomiń.
		}

		foreach ( $season_terms as $season_term ) {
			$season_name = (string) $season_term->name;
			if ( '' === $season_name || ! ctype_digit( $season_name ) ) {
				continue; // sezon nienumeryczny — nie sezon api-football.
			}
			if ( hajlajty_fixtures_pair_has_matches( (int) $league_term->term_id, (int) $season_term->term_id ) ) {
				$pairs[] = array(
					'league' => $league_id,
					'season' => (int) $season_name,
				);
			}
		}
	}

	return $pairs;
}

/**
 * Czy istnieje choć jeden mecz przypisany JEDNOCZEŚNIE do termu rozgrywek i sezonu?
 * Tani `WP_Query` (tylko ids, 1 wynik, bez SQL_CALC_FOUND_ROWS) — sygnał „ta para
 * była importowana", więc cron ma co odświeżać.
 *
 * @param int $league_term_id term_id taksonomii `rozgrywki`.
 * @param int $season_term_id term_id taksonomii `sezon`.
 * @return bool
 */
function hajlajty_fixtures_pair_has_matches( $league_term_id, $season_term_id ) {
	$query = new WP_Query(
		array(
			'post_type'      => 'mecz',
			'post_status'    => 'publish',
			'fields'         => 'ids',
			'posts_per_page' => 1,
			'no_found_rows'  => true,
			'tax_query'      => array(
				'relation' => 'AND',
				array(
					'taxonomy' => 'rozgrywki',
					'field'    => 'term_id',
					'terms'    => $league_term_id,
				),
				array(
					'taxonomy' => 'sezon',
					'field'    => 'term_id',
					'terms'    => $season_term_id,
				),
			),
		)
	);

	return $query->have_posts();
}

/**
 * Callback eventu: pełny import każdej aktywnej pary (liga, sezon). Brak par =
 * zero zapytań do API. Reużywa `collect_fixtures` + `run_batch` (jak `wp hajlajty
 * import`), więc slug/dedup/taksonomie działają identycznie. Loguje przez
 * `hajlajty_import_log` (pod cronem → error_log).
 */
function hajlajty_fixtures_import_tick() {
	$pairs = hajlajty_fixtures_scheduled_pairs();
	if ( empty( $pairs ) ) {
		return; // brak zaimportowanych par — nic do odświeżenia (budżet).
	}

	$inserted = 0;
	$updated  = 0;
	$skipped  = 0;
	foreach ( $pairs as $pair ) {
		$fixtures = hajlajty_import_collect_fixtures( $pair );
		if ( is_wp_error( $fixtures ) ) {
			hajlajty_import_log(
				sprintf( 'cron fixtures: liga %d sezon %d — %s', $pair['league'], $pair['season'], $fixtures->get_error_message() ),
				'warning'
			);
			continue;
		}
		if ( empty( $fixtures ) ) {
			continue; // api-football zwróciło pustą listę — nic do przetworzenia.
		}

		$counts    = hajlajty_import_run_batch( $fixtures );
		$inserted += $counts['inserted'];
		$updated  += $counts['updated'];
		$skipped  += $counts['skipped'];
	}

	hajlajty_import_log(
		sprintf(
			'cron fixtures import: par %d, dodano %d, zaktualizowano %d, pominięto %d.',
			count( $pairs ),
			$inserted,
			$updated,
			$skipped
		)
	);
}
add_action( HAJLAJTY_FIXTURES_CRON_HOOK, 'hajlajty_fixtures_import_tick' );
