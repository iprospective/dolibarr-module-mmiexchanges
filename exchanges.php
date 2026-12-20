<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    mmiexchanges/exchanges.php
 * \ingroup mmiexchanges
 * \brief   Onglet « Échanges » d'une fiche (RM4070) : échanges rattachés (un tiers inclut ses
 *          contacts), filtres, pagination, rattachement et détachement manuels, et lignes apportées
 *          par d'autres modules via le hook `addExchangeRows` (contexte `mmiexchangestab`).
 */

require_once __DIR__.'/main_load.inc.php';
dol_include_once('/mmiexchanges/class/mmiexchange.class.php');
dol_include_once('/mmiexchanges/class/mmiexchangereader.class.php');
dol_include_once('/mmiexchanges/class/mmiexchangestab.class.php');
dol_include_once('/mmiexchanges/class/mmiexchangedomainsuggest.class.php');
dol_include_once('/mmiexchanges/class/mmiexchangedomain.class.php');

/** @var DoliDB $db */
/** @var Translate $langs */
/** @var User $user */
/** @var HookManager $hookmanager */
$langs->loadLangs(array('mmiexchanges@mmiexchanges', 'companies', 'projects', 'propal', 'orders', 'bills', 'mails'));

$id = GETPOSTINT('id');
$element = GETPOST('objecttype', 'aZ09');
$action = GETPOST('action', 'aZ09');
$page = max(0, GETPOSTINT('page'));
$pageSize = MmiExchangesTab::PAGE_SIZE;

$key = MmiExchangesTab::keyOfElement($element);
if ($key === '' || $id <= 0 || !$user->hasRight('mmiexchanges', 'read')) {
	accessforbidden();
}
$def = MmiExchangesTab::OBJECTS[$key];

require_once DOL_DOCUMENT_ROOT.$def['file'];
$className = $def['class'];
$object = new $className($db);
if ($object->fetch($id) <= 0) {
	accessforbidden();
}
// Droit de voir la fiche elle-même (entité, tiers, périmètre) : contrôle natif.
if (!restrictedArea($user, $def['feature'], $object, $def['share'], $def['feature2'], $def['keyfield'], 'rowid', 0, 1)) {
	accessforbidden();
}

$reader = new MmiExchangeReader($db, $user);
$socId = $element === 'societe' ? (int) $object->id : (int) (!empty($object->socid) ? $object->socid : (!empty($object->fk_soc) ? $object->fk_soc : 0));

// ── Actions : rattacher / détacher à la main (droit « link ») ─────────────────
$canLink = $user->hasRight('mmiexchanges', 'link');
if (($action === 'attach' || $action === 'detach') && $canLink) {
	$fkExchange = GETPOSTINT('fk_exchange');
	$exchange = new MmiExchange($db);
	// L'échange doit être visible depuis cette fiche : on ne rattache que ce qu'on peut lire.
	$visible = false;
	foreach ($reader->listFor($element, $id, array(), MmiExchangeReader::MAX_LIMIT, 0) as $r) {
		if ((int) $r['id'] === $fkExchange) {
			$visible = true;
			break;
		}
	}
	if (!$visible) {
		setEventMessages($langs->trans('MMIExchangesNotVisible'), null, 'errors');
	} elseif ($action === 'attach') {
		list($targetType, $targetId) = array_pad(explode(':', GETPOST('target', 'alphanohtml'), 2), 2, '');
		$targetId = (int) $targetId;
		$targets = MmiExchangesTab::attachTargets($db, $reader, $socId);
		if (!isset($targets[$targetType][$targetId])) {
			setEventMessages($langs->trans('MMIExchangesBadTarget'), null, 'errors');
		} else {
			$res = $exchange->addLink($fkExchange, $targetType, $targetId, MmiExchange::ORIGIN_MANUAL, $user);
			setEventMessages($langs->trans($res > 0 ? 'MMIExchangesAttached' : ($res === 0 ? 'MMIExchangesAlreadyAttached' : 'Error')), null, $res < 0 ? 'errors' : 'mesgs');
		}
	} else {
		$res = $exchange->removeManualLink($fkExchange, $element, $id, $user);
		setEventMessages($langs->trans($res > 0 ? 'MMIExchangesDetached' : ($res === 0 ? 'MMIExchangesNotManual' : 'Error')), null, $res < 0 ? 'errors' : 'mesgs');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?objecttype='.urlencode($element).'&id='.$id);
	exit;
}

// ── Domaines déclarés (RM4300) : ajouter / retirer / sous-domaines ────────────
$canDeclare = $element === 'societe' && $user->hasRight('societe', 'creer');
if (in_array($action, array('adddomain', 'removedomain', 'subdomains'), true) && $canDeclare) {
	$dom = new MmiExchangeDomain($db);
	if ($action === 'adddomain') {
		$r = $dom->add($user, GETPOST('domain', 'alphanohtml'), (int) $object->id, GETPOSTINT('with_subdomains') ? true : false, '', true);
		setEventMessages($r > 0 ? $langs->trans('MMIExchangesDomainAdded', $dom->domain ?: GETPOST('domain', 'alphanohtml')) : $dom->error, null, $r > 0 ? 'mesgs' : 'errors');
	} else {
		$fkDomain = GETPOSTINT('fk_domain');
		$own = array_column($dom->forThirdparty((int) $object->id), null, 'id');
		if (!isset($own[$fkDomain])) {
			setEventMessages($langs->trans('MMIExchangesDomainNotOwned'), null, 'errors');
		} elseif ($action === 'removedomain') {
			$r = $dom->remove($fkDomain, $user, true);
			setEventMessages($r > 0 ? $langs->trans('MMIExchangesDomainRemoved', $own[$fkDomain]['domain']) : $dom->error, null, $r > 0 ? 'mesgs' : 'errors');
		} else {
			$dom->update($fkDomain, $user, empty($own[$fkDomain]['with_subdomains']), null, true);
		}
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?objecttype='.urlencode($element).'&id='.$id);
	exit;
}

// ── Domaines proposés pour un tiers (RM4295) : déclarer / ignorer ─────────────
if (($action === 'declaredomain' || $action === 'rejectdomain') && $canDeclare) {
	$domain = strtolower(trim(GETPOST('domain', 'alphanohtml')));
	$suggest = new MmiExchangeDomainSuggest($db);
	// Seul un domaine effectivement proposé peut être déclaré ou ignoré d'ici
	$proposed = in_array($domain, array_column($suggest->suggestFor($object, 50), 'domain'), true);
	if (!$proposed) {
		setEventMessages($langs->trans('MMIExchangesDomainNotProposed'), null, 'errors');
	} elseif ($action === 'declaredomain') {
		$n = $suggest->declare($object, $domain, $user);
		setEventMessages($n >= 0 ? $langs->trans('MMIExchangesDomainDeclared', $domain, $n) : $langs->trans($suggest->error ?: 'Error'), null, $n >= 0 ? 'mesgs' : 'errors');
	} else {
		$r = $suggest->reject((int) $object->id, $domain, $user);
		setEventMessages($r >= 0 ? $langs->trans('MMIExchangesDomainRejected', $domain) : $suggest->error, null, $r >= 0 ? 'mesgs' : 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?objecttype='.urlencode($element).'&id='.$id);
	exit;
}

// ── Filtres et lecture ──────────────────────────────────────────────────────
$dateFrom = dol_mktime(0, 0, 0, GETPOSTINT('date_frommonth'), GETPOSTINT('date_fromday'), GETPOSTINT('date_fromyear'));
$dateTo = dol_mktime(23, 59, 59, GETPOSTINT('date_tomonth'), GETPOSTINT('date_today'), GETPOSTINT('date_toyear'));
$filters = MmiExchangesTab::filtersFromInput(array(
	'channel' => GETPOST('channel', 'aZ09'),
	'direction' => GETPOST('direction', 'aZ09'),
	'category' => GETPOST('category', 'aZ09'),
	'date_from' => $dateFrom ?: '',
	'date_to' => $dateTo ?: '',
));
// Une ligne de plus que la page pour savoir s'il y a une page suivante.
$exchanges = $reader->listFor($element, $id, $filters, $pageSize + 1, $page * $pageSize);
$hasNext = count($exchanges) > $pageSize;
$exchanges = array_slice($exchanges, 0, $pageSize);
$links = MmiExchangesTab::linksFor($db, array_column($exchanges, 'id'));

// Point d'extension : d'autres modules ajoutent leurs lignes (non paginées, première page seulement).
$hookRows = array();
if ($page === 0) {
	$hookmanager->initHooks(array(MmiExchangesTab::HOOK_CONTEXT));
	// 'source' : l'onglet appelant. Un module dont les échanges sont déjà dans les tables communes (mmimail
	// après RM4072) ne renvoie rien quand source = 'mmiexchanges' : sinon ses lignes apparaîtraient deux fois.
	$parameters = array('objecttype' => $element, 'id' => $id, 'filters' => $filters, 'source' => 'mmiexchanges');
	$dummy = new stdClass();
	$hookAction = '';
	$reshook = $hookmanager->executeHooks('addExchangeRows', $parameters, $dummy, $hookAction);
	if ($reshook >= 0 && !empty($hookmanager->resArray['exchange_rows']) && is_array($hookmanager->resArray['exchange_rows'])) {
		$hookRows = $hookmanager->resArray['exchange_rows'];
	}
}
$rows = MmiExchangesTab::mergeRows($exchanges, $hookRows);
$targets = $canLink ? MmiExchangesTab::attachTargets($db, $reader, $socId) : array();

// ── Affichage ───────────────────────────────────────────────────────────────
$form = new Form($db);
llxHeader('', $langs->trans('MMIExchangesTabTitle'), '', '', 0, 0, '', '', '', 'mod-mmiexchanges page-exchanges');

require_once DOL_DOCUMENT_ROOT.$def['lib'];
$head = call_user_func($def['head'], $object);
print dol_get_fiche_head($head, 'mmiexchanges', $langs->trans($def['label']), -1, $def['picto']);
dol_banner_tab($object, $def['banner'], '', 1);
print '<div class="underbanner clearboth"></div><br>';

$baseUrl = $_SERVER['PHP_SELF'].'?objecttype='.urlencode($element).'&id='.$id;

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" class="mmiexchanges-filters">';
print '<input type="hidden" name="objecttype" value="'.dol_escape_htmltag($element).'">';
print '<input type="hidden" name="id" value="'.$id.'">';
$sel = function ($name, $values, $current) use ($langs) {
	$h = '<select name="'.$name.'" class="flat"><option value="">'.$langs->trans('MMIExchangesAll_'.$name).'</option>';
	foreach ($values as $v) {
		$h .= '<option value="'.$v.'"'.($current === $v ? ' selected' : '').'>'.$langs->trans('MMIExchanges_'.$name.'_'.$v).'</option>';
	}
	return $h.'</select> ';
};
print $sel('channel', MmiExchange::CHANNELS, $filters['channel'] ?? '');
print $sel('direction', MmiExchange::DIRECTIONS, $filters['direction'] ?? '');
print $sel('category', MmiExchange::CATEGORIES, $filters['category'] ?? '');
print $langs->trans('DateStart').' '.$form->selectDate($dateFrom ?: -1, 'date_from', 0, 0, 1, '', 1, 0).' ';
print $langs->trans('DateEnd').' '.$form->selectDate($dateTo ?: -1, 'date_to', 0, 0, 1, '', 1, 0).' ';
print '<input type="submit" class="button small" value="'.$langs->trans('Search').'">';
print '</form><br>';

// Domaines déclarés (RM4300), puis domaines proposés (RM4295) : première page seulement
if ($element === 'societe' && $page === 0) {
	$declared = (new MmiExchangeDomain($db))->forThirdparty((int) $object->id);
	if ($declared || $canDeclare) {
		print '<div class="mmiexchanges-domains"><table class="noborder centpercent"><tr class="liste_titre"><th colspan="3">'
			.$form->textwithpicto($langs->trans('MMIExchangesDomainsTitle'), $langs->trans('MMIExchangesDomainsHelp')).'</th></tr>';
		foreach ($declared as $dd) {
			print '<tr class="oddeven"><td><span class="fas fa-at pictofixedwidth opacitymedium"></span><strong>'.dol_escape_htmltag($dd['domain']).'</strong></td>';
			print '<td class="opacitymedium">'.$langs->trans($dd['with_subdomains'] ? 'MMIExchangesDomainWithSub' : 'MMIExchangesDomainWithoutSub').'</td><td class="right nowraponall">';
			if ($canDeclare) {
				foreach (array('subdomains' => array($dd['with_subdomains'] ? 'MMIExchangesDomainSubOff' : 'MMIExchangesDomainSubOn', 'button small button-cancel'), 'removedomain' => array('MMIExchangesDomainRemove', 'button small button-cancel')) as $act => $btn) {
					print '<form method="POST" action="'.$baseUrl.'" class="inline-block"><input type="hidden" name="token" value="'.newToken().'">';
					print '<input type="hidden" name="action" value="'.$act.'"><input type="hidden" name="fk_domain" value="'.$dd['id'].'">';
					print '<input type="submit" class="'.$btn[1].'" value="'.dol_escape_htmltag($langs->trans($btn[0])).'"></form> ';
				}
			}
			print '</td></tr>';
		}
		if ($canDeclare) {
			print '<tr class="oddeven"><td colspan="3"><form method="POST" action="'.$baseUrl.'"><input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="adddomain">';
			print '<input type="text" name="domain" class="flat minwidth200" placeholder="'.dol_escape_htmltag($langs->trans('MMIExchangesDomainPlaceholder')).'"> ';
			print '<label><input type="checkbox" name="with_subdomains" value="1" checked> '.$langs->trans('MMIExchangesDomainWithSub').'</label> ';
			print '<input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('Add')).'"></form></td></tr>';
		}
		print '</table></div><br>';
	}
}
if ($canDeclare && $page === 0) {
	$suggestions = (new MmiExchangeDomainSuggest($db))->suggestFor($object, 5);
	if ($suggestions) {
		print '<div class="mmiexchanges-domain-suggest">';
		print '<table class="noborder centpercent"><tr class="liste_titre"><th colspan="3">'.$form->textwithpicto($langs->trans('MMIExchangesDomainSuggestTitle'), $langs->trans('MMIExchangesDomainSuggestHelp')).'</th></tr>';
		foreach ($suggestions as $sg) {
			print '<tr class="oddeven"><td><span class="fas fa-at pictofixedwidth opacitymedium"></span><strong>'.dol_escape_htmltag($sg['domain']).'</strong></td>';
			print '<td class="opacitymedium">'.$langs->trans('MMIExchangesDomainSuggestCount', $sg['nb']).'</td><td class="right nowraponall">';
			foreach (array('declaredomain' => array('MMIExchangesDomainDeclare', 'button small'), 'rejectdomain' => array('MMIExchangesDomainReject', 'button small button-cancel')) as $act => $btn) {
				print '<form method="POST" action="'.$baseUrl.'" class="inline-block">';
				print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="'.$act.'">';
				print '<input type="hidden" name="domain" value="'.dol_escape_htmltag($sg['domain']).'">';
				print '<input type="submit" class="'.$btn[1].'" value="'.dol_escape_htmltag($langs->trans($btn[0])).'"></form> ';
			}
			print '</td></tr>';
		}
		print '</table></div><br>';
	}
}

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Date').'</th><th></th><th>'.$langs->trans('MMIExchangesSubject').'</th>';
print '<th>'.$langs->trans('MMIExchangesLinkedTo').'</th>'.($canLink ? '<th></th>' : '').'</tr>';

if (empty($rows)) {
	print '<tr class="oddeven"><td colspan="'.($canLink ? 5 : 4).'"><span class="opacitymedium">'.$langs->trans('MMIExchangesNone').'</span></td></tr>';
}
foreach ($rows as $r) {
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_print_date($r['ts'], 'dayhour').'</td>';
	if ($r['kind'] === 'hook') {
		// Ligne d'un autre module : contenu HTML fourni par lui (contrat du hook addExchangeRows).
		$icon = MmiExchangesTab::CHANNEL_ICONS[$r['channel'] ?? 'other'] ?? '•';
		print '<td class="nowraponall">'.$icon.' '.(($r['direction'] ?? '') === 'in' ? '↙' : '↗').'</td>';
		print '<td>'.($r['subject'] ?? '').(!empty($r['excerpt']) ? '<br><span class="opacitymedium small">'.dol_escape_htmltag(dol_trunc($r['excerpt'], 160)).'</span>' : '').'</td>';
		print '<td>'.($r['links'] ?? '').(!empty($r['module']) ? ' <span class="badge">'.dol_escape_htmltag($r['module']).'</span>' : '').'</td>';
		print $canLink ? '<td></td>' : '';
		print '</tr>';
		continue;
	}
	$icon = MmiExchangesTab::CHANNEL_ICONS[$r['channel']] ?? '•';
	print '<td class="nowraponall" title="'.dol_escape_htmltag($langs->trans('MMIExchanges_channel_'.$r['channel']).' · '.$langs->trans('MMIExchanges_direction_'.$r['direction'])).'">'
		.$icon.' '.($r['direction'] === 'in' ? '↙' : '↗')
		.(!empty($r['is_private']) ? ' 🔒' : '').(!empty($r['has_attachments']) ? ' 📎' : '').'</td>';
	print '<td>'.dol_escape_htmltag($r['subject'] ?: $langs->trans('MMIExchangesNoSubject'));
	if (!empty($r['excerpt'])) {
		print '<br><span class="opacitymedium small">'.dol_escape_htmltag(dol_trunc($r['excerpt'], 160)).'</span>';
	}
	print '</td>';
	$manualHere = false;
	$labels = array();
	foreach ($links[$r['id']] ?? array() as $l) {
		if ($l['element_type'] === $element && $l['fk_element'] === $id) {
			$manualHere = $manualHere || $l['origin'] === MmiExchange::ORIGIN_MANUAL;
			continue;
		}
		$labels[] = '<span class="badge badge-secondary" title="'.dol_escape_htmltag($l['origin']).'">'.dol_escape_htmltag($l['element_type'].' #'.$l['fk_element']).'</span>';
	}
	print '<td>'.implode(' ', array_unique($labels)).'</td>';
	if ($canLink) {
		print '<td class="nowraponall right">';
		if ($targets) {
			print '<form method="POST" action="'.$baseUrl.'" class="inline-block">';
			print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="attach">';
			print '<input type="hidden" name="fk_exchange" value="'.((int) $r['id']).'">';
			print '<select name="target" class="flat maxwidth200">';
			foreach ($targets as $tType => $list) {
				print '<optgroup label="'.dol_escape_htmltag($langs->trans(MmiExchangesTab::ATTACH_TARGETS[$tType]['label'])).'">';
				foreach ($list as $tId => $tLabel) {
					print '<option value="'.$tType.':'.$tId.'">'.dol_escape_htmltag($tLabel).'</option>';
				}
				print '</optgroup>';
			}
			print '</select> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('MMIExchangesAttach').'"></form>';
		}
		if ($manualHere) {
			print ' <a class="button smallpaddingimp button-cancel" href="'.$baseUrl.'&action=detach&fk_exchange='.((int) $r['id']).'&token='.newToken().'">'.$langs->trans('MMIExchangesDetach').'</a>';
		}
		print '</td>';
	}
	print '</tr>';
}
print '</table></div>';

// Pagination simple : page précédente / suivante, filtres conservés.
$qs = $_GET;
unset($qs['page']);
$pager = array();
if ($page > 0) {
	$pager[] = '<a class="button small" href="'.$_SERVER['PHP_SELF'].'?'.http_build_query(array_merge($qs, array('page' => $page - 1))).'">&larr; '.$langs->trans('Previous').'</a>';
}
if ($hasNext) {
	$pager[] = '<a class="button small" href="'.$_SERVER['PHP_SELF'].'?'.http_build_query(array_merge($qs, array('page' => $page + 1))).'">'.$langs->trans('Next').' &rarr;</a>';
}
if ($pager) {
	print '<div class="center">'.implode(' ', $pager).'</div>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
