<?php
/* Amorce des tests unitaires sans base ni Dolibarr : quelques fonctions du cœur en bouchons. */
define('DOL_DOCUMENT_ROOT', __DIR__.'/stubs');
function dol_include_once($path)
{
	// Le module testé est celui qui porte ce test (worktree compris), pas une autre copie de custom/.
	if (strpos($path, '/mmiexchanges/') === 0) {
		return require_once dirname(__DIR__, 2).substr($path, strlen('/mmiexchanges'));
	}
	return require_once dirname(__DIR__, 3).$path;
}
function getDolGlobalString($key, $default = '')
{
	return $GLOBALS['TEST_CONF'][$key] ?? $default;
}
function getDolGlobalInt($key, $default = 0)
{
	return (int) ($GLOBALS['TEST_CONF'][$key] ?? $default);
}
function dol_trunc($s, $size = 40, $trunc = 'right', $stringencoding = 'UTF-8', $nodot = 0)
{
	if (mb_strlen($s, 'UTF-8') <= $size) {
		return $s;
	}
	return mb_substr($s, 0, $size, 'UTF-8').($nodot ? '' : '…');
}
class User
{
	public $id = 1;
}

$GLOBALS['TEST_FAILS'] = 0;
function check($label, $condition)
{
	echo ($condition ? 'OK  ' : 'KO  ').$label."\n";
	if (!$condition) {
		$GLOBALS['TEST_FAILS']++;
	}
}
