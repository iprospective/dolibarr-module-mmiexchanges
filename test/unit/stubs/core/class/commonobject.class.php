<?php
// Bouchon de CommonObject pour les tests unitaires sans Dolibarr.
abstract class CommonObject
{
	public $db;
	public $id;
	public $error;
	public $oldcopy;
}
