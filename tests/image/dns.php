<?php
/*
 * A name server that knows A records and fails every AAAA query, as some
 * routers and cluster setups do.
 *
 *   php dns.php <servfail|silent> <name=address...>
 */
$known = array();
foreach (array_slice($argv, 2) as $arg) {
    list($name, $ip) = explode('=', $arg);
    $known[strtolower($name)] = inet_pton($ip);
}
$s = stream_socket_server('udp://0.0.0.0:53', $errno, $error,
    STREAM_SERVER_BIND);
while (($q = stream_socket_recvfrom($s, 512, 0, $from)) !== false) {
    $name = '';
    for ($i = 12; ($n = ord($q[$i])) > 0; $i += $n + 1)
        $name .= ($name === '' ? '' : '.').substr($q, $i + 1, $n);
    $question = substr($q, 12, $i + 5 - 12);
    $type = unpack('n', substr($q, $i + 1, 2))[1];
    $name = strtolower($name);
    $answer = '';
    $code = 0;
    if (!isset($known[$name]))
        $code = 3;
    else if ($type === 1)
        $answer = "\xc0\x0c".pack('nnNn', 1, 1, 60, 4).$known[$name];
    else if ($argv[1] === 'silent')
        continue;
    else
        $code = 2;
    stream_socket_sendto($s, substr($q, 0, 2).pack('nnnnn', 0x8180 | $code,
        1, $answer === '' ? 0 : 1, 0, 0).$question.$answer, 0, $from);
}
