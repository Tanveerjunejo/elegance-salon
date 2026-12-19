<?php

function blocked_email_domains(): array {
    return [
        'mailinator.com','guerrillamail.com','guerrillamail.net','guerrillamail.org','guerrillamail.biz','guerrillamail.de','sharklasers.com','grr.la',
        'guerrillamailblock.com','pokemail.net','spam4.me','10minutemail.com','10minutemail.net','10minutemail.org','20minutemail.com','tempmail.com',
        'temp-mail.org','temp-mail.io','tempmail.net','tempmail.dev','tempmailo.com','tempail.com','tempinbox.com','temporary-mail.net','throwawaymail.com',
        'yopmail.com','yopmail.net','yopmail.fr','cool.fr.nf','jetable.fr.nf','nospam.ze.tc','nomail.xl.cx','mega.zik.dj','speed.1s.fr','courriel.fr.nf',
        'moncourrier.fr.nf','monemail.fr.nf','monmail.fr.nf','trashmail.com','trashmail.net','trashmail.de','trashmail.me','trash-mail.com','trashmail.io',
        'getnada.com','nada.email','nada.ltd','dispostable.com','fakeinbox.com','fakemail.net','fake-mail.net','fakemailgenerator.com','mailnesia.com',
        'maildrop.cc','mailcatch.com','mailforspam.com','mailnull.com','mintemail.com','mytemp.email','mytrashmail.com','mohmal.com','moakt.com','moakt.cc',
        'emailondeck.com','email-fake.com','emailfake.com','emailtemporanea.com','emailtemporanea.net','33mail.com','anonaddy.com','anonbox.net',
        'burnermail.io','byom.de','crazymailing.com','deadaddress.com','discard.email','discardmail.com','discardmail.de','dropmail.me','e4ward.com',
        'easytrashmail.com','einrot.com','getairmail.com','gishpuppy.com','harakirimail.com','hidemail.de','incognitomail.com','inboxbear.com','inboxalias.com',
        'instantemailaddress.com','jourrapide.com','kasmail.com','klzlk.com','lroid.com','luxusmail.org','mail-temporaire.fr','mail.tm','mailbox92.biz',
        'mailexpire.com','mailfreeonline.com','mailimate.com','mailin8r.com','mailinator.net','mailinator2.com','mailmoat.com','mailsac.com','mailscrap.com',
        'mailtemp.info','mailtothis.com','mailzilla.com','meltmail.com','mt2015.com','mvrht.net','my10minutemail.com','nowmymail.com','objectmail.com',
        'proxymail.eu','rcpt.at','rmqkr.net','safetymail.info','sendspamhere.com','shieldemail.com','shitmail.me','sneakemail.com','sogetthis.com','spamavert.com',
        'spambog.com','spambox.us','spamcero.com','spamex.com','spamfree24.org','spamgourmet.com','spamhereplease.com','spamhole.com','spaml.com','spamspot.com',
        'superrito.com','teleworm.us','armyspy.com','cuvox.de','dayrep.com','fleckens.hu','gustr.com','rhyta.com','tafmail.com','temp.emeraldwebmail.com',
        'tempemail.net','tempinbox.co.uk','tempr.email','tempsky.com','thankyou2010.com','thisisnotmyrealemail.com','throwam.com','tmail.ws','tmailinator.com',
        'trbvm.com','trillianpro.com','twinmail.de','vomoto.com','wegwerfmail.de','wegwerfmail.net','wh4f.org','xagloo.com','yepmail.net','zehnminutenmail.de',
        'zippymail.info','mailpoof.com','emailna.co','tmpmail.org','tmpmail.net','tmpeml.com','inboxkitten.com','linshiyouxiang.net','luxmail.top','sharklasers.net',
        'guerrillamail.info','rover.info','mailbox.in.ua','1secmail.com','1secmail.net','1secmail.org','esiix.com','wwjmp.com','xojxe.com','yoggm.com','vjuum.com',
        'laafd.com','txcct.com','dcctb.com','kzccv.com','qiott.com','wuuvo.com','icznn.com','ezztt.com','awiki.org','cyber.dc','zeroe.ml','example.com','test.com',
    ];
}

function email_domain_is_blocked(string $domain): bool {
    $domain = strtolower(trim($domain));
    foreach (blocked_email_domains() as $bad) {
        if ($domain === $bad || (strlen($domain) > strlen($bad) && substr($domain, -strlen($bad) - 1) === '.' . $bad)) {
            return true;
        }
    }
    return false;
}

function email_real_problem(string $email): string {
    $email = strtolower(trim($email));
    $at = strrpos($email, '@');
    if ($at === false) {
        return 'Enter a valid email address.';
    }
    $local = substr($email, 0, $at);
    $domain = substr($email, $at + 1);

    if (email_domain_is_blocked($domain)) {
        return 'Temporary or disposable email addresses are not allowed. Please use your real email address.';
    }
    if ($domain === 'gmail.com' || $domain === 'googlemail.com') {
        $core = str_replace('.', '', $local);
        if (!preg_match('/^[a-z0-9]{6,30}$/', $core) || !preg_match('/^[a-z0-9]/', $local)) {
            return 'This Gmail address is not valid. Real Gmail addresses have 6 to 30 letters or numbers before @gmail.com.';
        }
    }

    if (function_exists('checkdnsrr') && checkdnsrr('gmail.com.', 'MX')) {
        if (!checkdnsrr($domain . '.', 'MX') && !checkdnsrr($domain . '.', 'A')) {
            return 'The domain "' . $domain . '" cannot receive email. Please check the spelling of your email address.';
        }
    }
    return '';
}
