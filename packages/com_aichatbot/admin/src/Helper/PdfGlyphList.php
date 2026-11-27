<?php
/**
 * @package     Com_Aichatbot
 * @license     GNU General Public License version 2 or later
 */

namespace Vendor\Component\Aichatbot\Administrator\Helper;

defined('_JEXEC') or die;

/**
 * Adobe Glyph List subset (Latin, Greek, Cyrillic, common punctuation/ligatures):
 * lets the PDF reader turn glyph names used in font "Differences" encodings into characters.
 */
class PdfGlyphList
{
    protected static $map;

    protected const DATA = 'A:41,AE:C6,AEacute:1FC,Aacute:C1,Abreve:102,Acircumflex:C2,Adieresis:C4,Agrave:C0,Alpha:391,Alphatonos:386,Amacron:100,Aogonek:104,Aring:C5,Aringacute:1FA,Atilde:C3,B:42,Beta:392,C:43,Cacute:106,Ccaron:10C,Ccedilla:C7,Ccircumflex:108,Cdotaccent:10A,Chi:3A7,D:44,Dcaron:10E,Dcroat:110,E:45,Eacute:C9,Ebreve:114,Ecaron:11A,Ecircumflex:CA,Edieresis:CB,Edotaccent:116,Egrave:C8,Emacron:112,Eng:14A,Eogonek:118,Epsilon:395,Epsilontonos:388,Eta:397,Etatonos:389,Eth:D0,Euro:20AC,F:46,G:47,Gamma:393,Gbreve:11E,Gcaron:1E6,Gcircumflex:11C,Gdotaccent:120,H:48,Hbar:126,Hcircumflex:124,I:49,IJ:132,Iacute:CD,Ibreve:12C,Icircumflex:CE,Idieresis:CF,Idotaccent:130,Igrave:CC,Imacron:12A,Iogonek:12E,Iota:399,Iotadieresis:3AA,Iotatonos:38A,Itilde:128,J:4A,Jcircumflex:134,K:4B,Kappa:39A,L:4C,Lacute:139,Lambda:39B,Lcaron:13D,Ldot:13F,Lslash:141,M:4D,Mu:39C,N:4E,Nacute:143,Ncaron:147,Ntilde:D1,Nu:39D,O:4F,OE:152,Oacute:D3,Obreve:14E,Ocircumflex:D4,Odieresis:D6,Ograve:D2,Ohorn:1A0,Ohungarumlaut:150,Omacron:14C,Omegatonos:38F,Omicron:39F,Omicrontonos:38C,Oslash:D8,Oslashacute:1FE,Otilde:D5,P:50,Phi:3A6,Pi:3A0,Psi:3A8,Q:51,R:52,Racute:154,Rcaron:158,Rho:3A1,S:53,Sacute:15A,Scaron:160,Scedilla:15E,Scircumflex:15C,Sigma:3A3,T:54,Tau:3A4,Tbar:166,Tcaron:164,Theta:398,Thorn:DE,U:55,Uacute:DA,Ubreve:16C,Ucircumflex:DB,Udieresis:DC,Ugrave:D9,Uhorn:1AF,Uhungarumlaut:170,Umacron:16A,Uogonek:172,Upsilon:3A5,Upsilon1:3D2,Upsilondieresis:3AB,Upsilontonos:38E,Uring:16E,Utilde:168,V:56,W:57,Wcircumflex:174,X:58,Xi:39E,Y:59,Yacute:DD,Ycircumflex:176,Ydieresis:178,Z:5A,Zacute:179,Zcaron:17D,Zdotaccent:17B,Zeta:396,a:61,aacute:E1,abreve:103,acircumflex:E2,acute:B4,adieresis:E4,ae:E6,aeacute:1FD,agrave:E0,alpha:3B1,alphatonos:3AC,amacron:101,ampersand:26,anoteleia:387,aogonek:105,aring:E5,aringacute:1FB,arrowdown:2193,arrowleft:2190,arrowright:2192,arrowup:2191,asciicircum:5E,asciitilde:7E,asterisk:2A,at:40,atilde:E3,b:62,backslash:5C,bar:7C,beta:3B2,braceleft:7B,braceright:7D,bracketleft:5B,bracketright:5D,brokenbar:A6,bullet:2022,c:63,cacute:107,ccaron:10D,ccedilla:E7,ccircumflex:109,cdotaccent:10B,cedilla:B8,cent:A2,chi:3C7,colon:3A,comma:2C,copyright:A9,currency:A4,d:64,dagger:2020,daggerdbl:2021,dcaron:10F,dcroat:111,degree:B0,delta:3B4,dieresis:A8,dieresistonos:385,divide:F7,dollar:24,dotlessi:131,e:65,eacute:E9,ebreve:115,ecaron:11B,ecircumflex:EA,edieresis:EB,edotaccent:117,egrave:E8,eight:38,ellipsis:2026,emacron:113,emdash:2014,endash:2013,eng:14B,eogonek:119,epsilon:3B5,epsilontonos:3AD,equal:3D,eta:3B7,etatonos:3AE,eth:F0,exclam:21,exclamdbl:203C,exclamdown:A1,f:66,figuredash:2012,five:35,florin:192,four:34,fraction:2044,g:67,gamma:3B3,gbreve:11F,gcaron:1E7,gcircumflex:11D,gdotaccent:121,germandbls:DF,grave:60,greater:3E,guillemotleft:AB,guillemotright:BB,guilsinglleft:2039,guilsinglright:203A,h:68,hbar:127,hcircumflex:125,hyphen:2D,i:69,iacute:ED,ibreve:12D,icircumflex:EE,idieresis:EF,igrave:EC,ij:133,imacron:12B,iogonek:12F,iota:3B9,iotadieresis:3CA,iotadieresistonos:390,iotatonos:3AF,itilde:129,j:6A,jcircumflex:135,k:6B,kappa:3BA,kgreenlandic:138,l:6C,lacute:13A,lambda:3BB,lcaron:13E,ldot:140,less:3C,logicalnot:AC,longs:17F,lslash:142,m:6D,macron:AF,minus:2212,minute:2032,mu:B5,multiply:D7,n:6E,nacute:144,napostrophe:149,ncaron:148,nine:39,ntilde:F1,nu:3BD,numbersign:23,o:6F,oacute:F3,obreve:14F,ocircumflex:F4,odieresis:F6,oe:153,ograve:F2,ohorn:1A1,ohungarumlaut:151,omacron:14D,omega:3C9,omega1:3D6,omegatonos:3CE,omicron:3BF,omicrontonos:3CC,one:31,onedotenleader:2024,onehalf:BD,onequarter:BC,ordfeminine:AA,ordmasculine:BA,oslash:F8,oslashacute:1FF,otilde:F5,p:70,paragraph:B6,parenleft:28,parenright:29,percent:25,period:2E,periodcentered:B7,perthousand:2030,phi:3C6,phi1:3D5,pi:3C0,plus:2B,plusminus:B1,psi:3C8,q:71,question:3F,questiondown:BF,quotedbl:22,quotedblbase:201E,quotedblleft:201C,quotedblright:201D,quoteleft:2018,quotereversed:201B,quoteright:2019,quotesinglbase:201A,quotesingle:27,r:72,racute:155,rcaron:159,registered:AE,rho:3C1,s:73,sacute:15B,scaron:161,scedilla:15F,scircumflex:15D,second:2033,section:A7,semicolon:3B,seven:37,sigma:3C3,sigma1:3C2,six:36,slash:2F,space:20,sterling:A3,t:74,tau:3C4,tbar:167,tcaron:165,theta:3B8,theta1:3D1,thorn:FE,three:33,threequarters:BE,tonos:384,trademark:2122,two:32,twodotenleader:2025,u:75,uacute:FA,ubreve:16D,ucircumflex:FB,udieresis:FC,ugrave:F9,uhorn:1B0,uhungarumlaut:171,umacron:16B,underscore:5F,underscoredbl:2017,uogonek:173,upsilon:3C5,upsilondieresis:3CB,upsilondieresistonos:3B0,upsilontonos:3CD,uring:16F,utilde:169,v:76,w:77,wcircumflex:175,x:78,xi:3BE,y:79,yacute:FD,ycircumflex:177,ydieresis:FF,yen:A5,z:7A,zacute:17A,zcaron:17E,zdotaccent:17C,zero:30,zeta:3B6';

    public static function lookup(string $name): ?string
    {
        if (self::$map === null) {
            self::$map = ['ff' => 0xFB00, 'fi' => 0xFB01, 'fl' => 0xFB02, 'ffi' => 0xFB03, 'ffl' => 0xFB04, 'bullet' => 0x2022];
            foreach (explode(',', self::DATA) as $pair) {
                [$n, $hex] = explode(':', $pair);
                self::$map[$n] = hexdec($hex);
            }
        }

        if (isset(self::$map[$name])) {
            return self::cp(self::$map[$name]);
        }

        if (preg_match('/^uni([0-9A-Fa-f]{4})/', $name, $m)) {
            return self::cp(hexdec($m[1]));
        }

        if (preg_match('/^u([0-9A-Fa-f]{4,6})$/', $name, $m)) {
            return self::cp(hexdec($m[1]));
        }

        return null;
    }

    protected static function cp(int $cp): string
    {
        return mb_chr($cp, 'UTF-8') ?: '';
    }
}
