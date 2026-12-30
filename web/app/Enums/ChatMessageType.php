<?php

namespace App\Enums;

/**
 * hivee のチャット区分。
 * カラーリングは React で管理し、DB には色を保存しない。
 */
enum ChatMessageType: int
{
    case Normal = 1;          // GPSの現在地から半径5マス。履歴は送信時の閲覧者だけ。
    case VillageMember = 2;   // #: 所属する村
    case Global = 3;          // **: 全体
    case Direct = 4;          // @: 個人
    // 旧都道府県などの5〜8は再利用しない。古い履歴・配信キューを交流へ混ぜないため。
    case Plaza = 9;           // 村民と、この村に妖精を駐屯させている所有者の交流広場
}
