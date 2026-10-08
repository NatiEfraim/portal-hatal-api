<?php

namespace App\Enums;

enum Role: string
{
    case ADMIN = 'admin';                    // מנהל מערכת – גישה לכל מסכי הניהול
    case ARCHIVE_VIEWER = 'archive_viewer';  // משתמש רגיל + צפייה בארכיון המשימות בלבד
    case USER = 'user';                      // משתמש רגיל – ללא גישה לניהול
}
