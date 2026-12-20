<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/class/mmiexchangedomainsuggest.class.php
 * \ingroup mmiexchanges
 * \brief   Propositions de domaine supposé pour un tiers (RM4295).
 *
 * Décision de Mathieu (2026-12-20) : « OK pour des propositions de rattachement de domaine supposé
 * lorsque le nom est proche de celui du tiers. » Aucun lien automatique : un domaine vu dans les échanges,
 * déclaré par aucun tiers, dont le nom ressemble à celui du tiers, est PROPOSÉ sur l'onglet Échanges.
 * « Déclarer » l'ajoute aux domaines du tiers (le recalcul RM4196 rattache alors les échanges) ;
 * « Ignorer » mémorise le refus pour ce tiers.
 */

if (!class_exists('MmiExchangeRelink')) {
	require_once __DIR__.'/mmiexchangerelink.class.php';
}

/**
 * Propositions de domaine supposé
 */
class MmiExchangeDomainSuggest
{
	/** Score minimal d'une proposition (0 à 1) */
	const MIN_SCORE = 0.8;

	/** Formes juridiques, mots vides et génériques ignorés dans le nom du tiers */
	const STOP_WORDS = array('sarl', 'sas', 'sasu', 'eurl', 'sa', 'sci', 'snc', 'scop', 'sca', 'selarl', 'gmbh', 'ltd', 'inc', 'llc',
		'ets', 'etablissements', 'etablissement', 'ste', 'societe', 'entreprise', 'groupe', 'group', 'cie', 'compagnie',
		'le', 'la', 'les', 'l', 'de', 'du', 'des', 'd', 'et', 'and', 'the', 'of', 'au', 'aux', 'en');

	/** Mots de métier génériques : un domaine fait seulement de ces mots (piscines.fr) n'identifie pas un tiers */
	const GENERIC_WORDS = array('piscine', 'piscines', 'pool', 'pools', 'spa', 'spas', 'batiment', 'btp', 'travaux', 'plomberie',
		'chauffage', 'electricite', 'service', 'services', 'conseil', 'conseils', 'immobilier', 'immo', 'transport', 'transports',
		'auto', 'autos', 'garage', 'informatique', 'jardin', 'jardins', 'paysage', 'paysages', 'construction', 'constructions',
		'renovation', 'habitat', 'maison', 'maisons', 'bois', 'energie', 'solaire', 'eau', 'france', 'sud', 'nord', 'est', 'ouest',
		'international', 'distribution', 'commerce', 'shop', 'boutique', 'store', 'online', 'web', 'digital', 'consulting',
		'equipement', 'equipements', 'materiaux', 'location', 'nettoyage', 'entretien', 'pro', 'expert', 'experts');

	/** Libellés de premier niveau qui ne sont pas le nom (www.dupont.fr, mail.dupont.co.uk) */
	const IGNORED_LABELS = array('www', 'mail', 'mx', 'smtp', 'email', 'contact', 'co', 'com', 'org', 'net', 'gouv',
		'nom', 'asso', 'presse', 'tm', 'perso');		// zones de second niveau françaises (lheureux.nom.fr)

	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ── Rapprochement (fonctions pures) ─────────────────────────────────────────

	/**
	 * Mots significatifs d'un nom de tiers : minuscules, sans accents ni ponctuation, sans formes
	 * juridiques ni mots vides.
	 *
	 * @param  string $name Nom
	 * @return string[]
	 */
	public static function nameTokens($name)
	{
		$s = self::fold($name);
		$s = str_replace('&', ' et ', $s);
		$s = preg_replace('/[^a-z0-9]+/', ' ', $s);
		$out = array();
		foreach (explode(' ', trim($s)) as $t) {
			if ($t !== '' && !in_array($t, self::STOP_WORDS, true)) {
				$out[] = $t;
			}
		}

		return $out;
	}

	/**
	 * Nom porté par un domaine : le libellé avant l'extension (dupont-piscines.fr → dupont-piscines ;
	 * mail.dupont.co.uk → dupont).
	 *
	 * @param  string $domain Domaine
	 * @return string
	 */
	public static function domainLabel($domain)
	{
		$labels = explode('.', strtolower(trim((string) $domain)));
		array_pop($labels);						// extension (fr, com…)
		while ($labels && in_array(end($labels), self::IGNORED_LABELS, true)) {
			array_pop($labels);					// co.uk, com.fr…
		}
		$labels = array_values(array_filter($labels, function ($l) {
			return !in_array($l, self::IGNORED_LABELS, true);
		}));

		return $labels ? (string) end($labels) : '';
	}

	/**
	 * Ressemblance entre un nom de tiers et un domaine, de 0 à 1.
	 *
	 * @param  string $name   Nom du tiers
	 * @param  string $domain Domaine
	 * @return float
	 */
	public static function score($name, $domain)
	{
		$tokens = self::nameTokens($name);
		$label = self::domainLabel($domain);
		if (!$tokens || $label === '') {
			return 0.0;
		}
		$compactName = implode('', $tokens);
		$compactDom = preg_replace('/[^a-z0-9]/', '', $label);
		$domTokens = array_values(array_filter(preg_split('/[^a-z0-9]+/', $label), 'strlen'));
		if ($compactDom === '' || strlen($compactDom) < 3) {
			return 0.0;
		}
		if ($compactDom === $compactName) {
			return 1.0;
		}
		// Domaine fait seulement de mots génériques du métier : n'identifie personne
		if (!array_diff($domTokens, self::GENERIC_WORDS) || in_array($compactDom, self::GENERIC_WORDS, true)) {
			return 0.0;
		}
		// Mots du domaine tous présents dans le nom (dupont-piscines ↔ Piscines Dupont), ou l'inverse. Au moins
		// un mot commun doit être distinctif (pas un mot générique du métier : 3b-constructions ↔ MB Constructions)
		$distinct = array_values(array_diff(array_unique($tokens), self::GENERIC_WORDS));
		$significant = array_values(array_filter($domTokens, function ($t) {
			return strlen($t) >= 3;
		}));
		$sigDistinct = array_values(array_diff($significant, self::GENERIC_WORDS));
		// Un seul mot doit couvrir au moins 60 % du nom (sinon : un mot d'un nom composé, typiquement
		// le nom de famille d'un particulier — fabre.la pour « Fabre Jean Marc »)
		$coverage = strlen(implode('', $significant)) / max(1, strlen($compactName));
		if ($sigDistinct && !array_diff($significant, $tokens) && (count($significant) >= 2 || $coverage >= 0.6)) {
			return 0.95;
		}
		if (count(array_unique($tokens)) >= 2 && $distinct && !array_diff($tokens, $domTokens)) {
			return 0.95;
		}
		// Comparaisons d'écriture sur les parties distinctives seulement (mots génériques retirés)
		$strip = function ($compact, array $words) {
			foreach ($words as $w) {
				if (in_array($w, self::GENERIC_WORDS, true)) {
					$compact = str_replace($w, '', $compact);
				}
			}
			return $compact;
		};
		$coreName = $strip($compactName, $tokens);
		$coreDom = $strip($compactDom, array_merge($domTokens, $tokens));
		if (strlen($coreName) < 3 || strlen($coreDom) < 3) {
			return 0.0;
		}
		// L'un contient l'autre (dupontpiscines.fr ↔ Dupont Piscines Sud), parties distinctives, 5 caractères au moins
		$short = strlen($coreDom) <= strlen($coreName) ? $coreDom : $coreName;
		$long = $short === $coreDom ? $coreName : $coreDom;
		// Domaine contenu dans le nom : 60 % suffisent (schenkel-electricite ↔ Schenkel David) ; nom contenu
		// dans un domaine plus long, le reste du domaine est inexpliqué : 75 % (misterdan ≠ Mister Pool)
		$min = $short === $coreDom ? 0.6 : 0.75;
		if (strlen($short) >= 5 && strpos($long, $short) !== false && strlen($short) / strlen($long) >= $min) {
			return 0.9;
		}
		// Sigle (« Bâtiment Travaux Publics Rhône » → btpr.fr)
		if (count($tokens) >= 3) {
			$initials = implode('', array_map(function ($t) {
				return $t[0];
			}, $tokens));
			if ($initials === $compactDom) {
				return 0.85;
			}
		}
		// Proximité d'écriture (faute de frappe, pluriel) sur les parties distinctives
		if (strlen($coreDom) <= 255 && strlen($coreName) <= 255) {
			$ratio = 1 - levenshtein($coreDom, $coreName) / max(strlen($coreDom), strlen($coreName));
			if ($ratio >= 0.85) {
				return round($ratio, 2);
			}
		}

		return 0.0;
	}

	/**
	 * Minuscules sans accents.
	 *
	 * @param  string $s Texte
	 * @return string
	 */
	private static function fold($s)
	{
		$s = mb_strtolower((string) $s, 'UTF-8');
		$t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
		if ($t !== false) {
			$s = $t;
		}

		return preg_replace('/[^a-z0-9&\s.-]/', '', strtolower($s));
	}

	// ── Propositions pour un tiers ──────────────────────────────────────────────

	/**
	 * Domaines proposés pour un tiers : vus chez des correspondants email des échanges, non grand public,
	 * déclarés par aucun tiers, non refusés pour ce tiers, dont le nom ressemble au sien.
	 *
	 * @param  Societe $soc   Tiers
	 * @param  int     $limit Nombre maximal
	 * @return array          Liste de array('domain' => …, 'nb' => échanges, 'score' => 0..1), meilleurs d'abord
	 */
	public function suggestFor($soc, $limit = 5)
	{
		$names = array_filter(array((string) $soc->name, (string) ($soc->name_alias ?? '')));
		$words = array();
		foreach ($names as $n) {
			foreach (self::nameTokens($n) as $t) {
				if (strlen($t) >= 3) {
					$words[$t] = $t;
				}
			}
		}
		if (!$words) {
			return array();
		}
		// Présélection en base : un mot du nom (ou son sigle) figure dans le domaine
		$likes = array();
		foreach ($words as $w) {
			$likes[] = "domain LIKE '%".$this->db->escape($this->db->escapeforlike($w))."%'";
		}
		$tokens = self::nameTokens(reset($names));
		if (count($tokens) >= 3) {
			$initials = implode('', array_map(function ($t) {
				return $t[0];
			}, $tokens));
			$likes[] = "domain LIKE '%".$this->db->escape($initials)."%'";
		}
		$p = $this->db->prefix();
		$sql = 'SELECT domain, SUM(nb_exchanges) AS nb FROM '.$p."mmiexchanges_address WHERE kind = 'email' AND domain IS NOT NULL AND domain <> ''";
		$sql .= ' AND ('.implode(' OR ', $likes).') GROUP BY domain ORDER BY nb DESC LIMIT 200';
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return array();
		}
		$rejected = $this->rejectedFor((int) $soc->id);
		$out = array();
		while ($o = $this->db->fetch_object($resql)) {
			$domain = strtolower((string) $o->domain);
			if (isset($rejected[$domain]) || MmiExchangeRelink::isPublicDomain($domain)) {
				continue;
			}
			$best = 0.0;
			foreach ($names as $n) {
				$best = max($best, self::score($n, $domain));
			}
			if ($best < self::MIN_SCORE) {
				continue;
			}
			if (MmiExchangeRelink::domainOwners($this->db, $domain)) {
				continue;		// déjà déclaré (par ce tiers ou un autre) : rien à proposer
			}
			$out[] = array('domain' => $domain, 'nb' => (int) $o->nb, 'score' => $best);
		}
		usort($out, function ($a, $b) {
			return $b['score'] <=> $a['score'] ?: $b['nb'] <=> $a['nb'];
		});

		return array_slice($out, 0, max(1, (int) $limit));
	}

	/**
	 * Domaines refusés pour un tiers.
	 *
	 * @param  int $fkSoc Tiers
	 * @return array      domaine => true
	 */
	public function rejectedFor($fkSoc)
	{
		$out = array();
		$resql = $this->db->query('SELECT domain FROM '.$this->db->prefix().'mmiexchanges_domain_reject WHERE fk_soc = '.((int) $fkSoc));
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[strtolower($o->domain)] = true;
		}

		return $out;
	}

	/**
	 * « Déclarer » : ajoute le domaine aux domaines déclarés du tiers, puis recalcule ses rattachements.
	 *
	 * @param  Societe $soc    Tiers
	 * @param  string  $domain Domaine (doit figurer parmi les propositions)
	 * @param  User    $user   Utilisateur
	 * @return int             Échanges rattachés (>= 0), -1 si erreur
	 */
	public function declare($soc, $domain, $user)
	{
		$domain = strtolower(trim((string) $domain));
		if (!MmiExchangeRelink::hasDomainField($this->db)) {
			$this->error = 'MMIExchangesNoDomainField';
			return -1;
		}
		$soc->fetch_optionals();
		$current = MmiExchangeRelink::parseDomains($soc->array_options['options_'.MmiExchangeRelink::DOMAIN_FIELD] ?? '', '');
		if (!in_array($domain, $current, true)) {
			$current[] = $domain;
		}
		$soc->array_options['options_'.MmiExchangeRelink::DOMAIN_FIELD] = implode(', ', $current);
		if ($soc->insertExtraFields('', $user) < 0) {
			$this->error = $soc->error;
			return -1;
		}
		$relink = new MmiExchangeRelink($this->db);
		$relink->relinkRecord('societe', (int) $soc->id, MmiExchangeRelink::collectValues('societe', $soc), (int) $user->id);

		return (int) $relink->stats['links_added'];
	}

	/**
	 * « Ignorer » : le domaine n'est plus proposé pour ce tiers.
	 *
	 * @param  int    $fkSoc  Tiers
	 * @param  string $domain Domaine
	 * @param  User   $user   Utilisateur
	 * @return int            1 si OK, 0 si déjà ignoré, -1 si erreur
	 */
	public function reject($fkSoc, $domain, $user)
	{
		global $conf;
		$domain = strtolower(trim((string) $domain));
		if (isset($this->rejectedFor($fkSoc)[$domain])) {
			return 0;
		}
		$sql = 'INSERT INTO '.$this->db->prefix().'mmiexchanges_domain_reject (entity, fk_soc, domain, fk_user, date_creation) VALUES ('
			.((int) $conf->entity).', '.((int) $fkSoc).", '".$this->db->escape($domain)."', ".((int) $user->id).", '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}
}
