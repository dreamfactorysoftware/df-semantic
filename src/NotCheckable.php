<?php

namespace DreamFactory\Core\Semantic;

use DreamFactory\Core\Exceptions\BadRequestException;

/**
 * The dry run of an entry was refused because of what the current role may
 * read, which says nothing about whether the entry is right.
 */
final class NotCheckable extends BadRequestException
{
}
