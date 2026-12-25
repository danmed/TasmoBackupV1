<?php
/* Editing is part of the device page now. This keeps old links alive. */
header('Location: '.(isset($_REQUEST['id'])
    ? 'listbackups.php?edit=1&id='.intval($_REQUEST['id']) : 'index.php'));
