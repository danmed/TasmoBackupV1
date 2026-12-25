<?php
/*
 * Written by the container when there is no config yet. The values come
 * from its environment. You can put fixed values in here instead.
 */
$DBType         =       getenv('DBTYPE') ?: 'sqlite';
$DBServer       =       getenv('MYSQL_SERVER') ?: '';
$DBUser         =       getenv('MYSQL_USERNAME') ?: '';
$DBPassword     =       getenv('MYSQL_PASSWORD') ?: '';
$DBName         =       getenv('DBNAME') ?: 'data/tasmobackup';
