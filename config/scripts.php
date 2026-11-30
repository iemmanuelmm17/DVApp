<?php
/**
 * DVApp prompt scripts — EVERY spoken prompt, in EVERY language.
 *
 * Format per script:
 *   'script_key' => [
 *       'en' => ['type' => 'tts', 'text' => '...', 'voice' => 'female', 'language' => 'en-US'],
 *       'yi' => ['type' => 'tts', 'text' => '...'],
 *       'he' => ['type' => 'tts', 'text' => '...'],
 *   ]
 *
 * type: 'tts' (<Say> text-to-speech) or 'wav' (<Play> audio file).
 *   tts needs 'text'. wav needs 'file' (filename under audio.wav_base_url
 *   or a full URL). 'voice'/'language' override config.php per script.
 *   Example wav entry:
 *   'en' => ['type' => 'wav', 'file' => 'welcome.wav'],
 *
 * Placeholders (replaced at runtime): {name} {phone} {email} {count}
 * {options} {plan} {status} {start} {end} {address} {auto_renew} {card}
 * {price} {currency} {warnings} {attempts_left} {message} {zip}
 *
 * Add a language: add it to config.php 'languages' and add an entry
 * for every key below. Missing entries fall back to English.
 */

declare(strict_types=1);

return [
    'welcome' => [
        'en' => ['type' => 'tts', 'text' => 'Thank you for calling Dee Voch.'],
        'yi' => ['type' => 'tts', 'text' => 'א דאנק אייך פארן רופן צו דעם פֿאָליטישן.'],
        'he' => ['type' => 'tts', 'text' => 'תודה שקראתם לדע וואך.'],
    ],
    'language_menu' => [
        // {options} is built from config.php languages (Press 1 for English...).
        'en' => ['type' => 'tts', 'text' => '{options}'],
        'yi' => ['type' => 'tts', 'text' => '{options}'],
        'he' => ['type' => 'tts', 'text' => '{options}'],
    ],
    'language_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please press 1 for English, 2 for Yiddish, or 3 for Hebrew.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע דריקט 1 פאר יידיש, 2 פאר ענגליש, אדער 3 פאר עברית.'],
        'he' => ['type' => 'tts', 'text' => 'נא ללחוץ 1 לעברית, 2 לאנגלית, או 3 ליידיש.'],
    ],
    'lookup_checking' => [
        'en' => ['type' => 'tts', 'text' => 'One moment, please.'],
        'yi' => ['type' => 'tts', 'text' => 'א מאמענט ביטע.'],
        'he' => ['type' => 'tts', 'text' => 'רגע אחד, בבקשה.'],
    ],
    'lookup_not_found' => [
        'en' => ['type' => 'tts', 'text' => 'We do not have an account for this phone number. I will transfer you to our office.'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן נישט קיין קאנטא פאר דעם טעלעפאן נומער. איך וועל אייך אריבערפירן צו אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'אין לנו חשבון עבור מספר טלפון זה. אעביר אותך למשרד שלנו.'],
    ],
    'lookup_found' => [
        'en' => ['type' => 'tts', 'text' => 'Thank you. I found your account. Let us verify you first.'],
        'yi' => ['type' => 'tts', 'text' => 'א דאנק. איך האב געפונען אייער קאנטא. לאמיר אייך ערשט פאריפיצירן.'],
        'he' => ['type' => 'tts', 'text' => 'תודה. מצאתי את החשבון שלך. בוא נאמת אותך קודם.'],
    ],
    'verification_choose_channel' => [
        'en' => ['type' => 'tts', 'text' => 'To verify you, we will send a 6 digit code. For a text message, press 1. For email, press 2.'],
        'yi' => ['type' => 'tts', 'text' => 'צו פאריפיצירן וועלן מיר שיקן א 6 שטעליגן קאוד. פאר א טעקסט מעסעדזש דריקט 1. פאר אימעיל דריקט 2.'],
        'he' => ['type' => 'tts', 'text' => 'כדי לאמת אותך, נשלח קוד בן 6 ספרות. להודעת טקסט לחץ 1. לאימייל לחץ 2.'],
    ],
    'verification_sent_sms' => [
        'en' => ['type' => 'tts', 'text' => 'We sent a code by text message. Please read it to me.'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן געשיקט א קאוד מיט טעקסט. ביטע ליינט מיר דעם קאוד.'],
        'he' => ['type' => 'tts', 'text' => 'שלחנו קוד בהודעת טקסט. נא הקרא לי את הקוד.'],
    ],
    'verification_sent_email' => [
        'en' => ['type' => 'tts', 'text' => 'We sent a code by email. Please read it to me.'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן געשיקט א קאוד מיט אימעיל. ביטע ליינט מיר דעם קאוד.'],
        'he' => ['type' => 'tts', 'text' => 'שלחנו קוד באימייל. נא הקרא לי את הקוד.'],
    ],
    'verification_failed' => [
        'en' => ['type' => 'tts', 'text' => 'We could not send a code. I will transfer you to our office.'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן נישט געקענט שיקן קיין קאוד. איך וועל אייך אריבערפירן צו אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'לא הצלחנו לשלוח קוד. אעביר אותך למשרד שלנו.'],
    ],
    'enter_code' => [
        'en' => ['type' => 'tts', 'text' => 'Please enter the 6 digit code now.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע אריין דעם 6 שטעליגן קאוד יעצט.'],
        'he' => ['type' => 'tts', 'text' => 'נא להזין עכשיו את הקוד בן 6 הספרות.'],
    ],
    'wrong_code' => [
        'en' => ['type' => 'tts', 'text' => 'That code is not correct. You have {attempts_left} tries left. Please enter the code again.'],
        'yi' => ['type' => 'tts', 'text' => 'דער קאוד איז נישט ריכטיג. איר האט נאך {attempts_left} פרואוון. ביטע אריין דעם קאוד נאכאמאל.'],
        'he' => ['type' => 'tts', 'text' => 'הקוד שגוי. נותרו לך {attempts_left} ניסיונות. נא להזין את הקוד שוב.'],
    ],
    'code_expired' => [
        'en' => ['type' => 'tts', 'text' => 'The code has expired. We will send a new code.'],
        'yi' => ['type' => 'tts', 'text' => 'דער קאוד איז אויסגעלאפן. מיר וועלן שיקן א נייעם קאוד.'],
        'he' => ['type' => 'tts', 'text' => 'הקוד פג תוקף. נשלח קוד חדש.'],
    ],
    'verified' => [
        'en' => ['type' => 'tts', 'text' => 'Thank you, you are verified.'],
        'yi' => ['type' => 'tts', 'text' => 'א דאנק, איר זייט פאריפיצירט.'],
        'he' => ['type' => 'tts', 'text' => 'תודה, אומתת בהצלחה.'],
    ],
    'choose_customer' => [
        'en' => ['type' => 'tts', 'text' => 'This phone number has more than one account. {options}'],
        'yi' => ['type' => 'tts', 'text' => 'דער טעלעפאן נומער האט מער ווי איין קאנטא. {options}'],
        'he' => ['type' => 'tts', 'text' => 'למספר טלפון זה יש יותר מחשבון אחד. {options}'],
    ],
    'main_menu' => [
        'en' => ['type' => 'tts', 'text' => 'Main menu. Press 1 to hear your subscriptions. Press 2 to change a delivery address. Press 3 to change auto renew. Press 4 for renewal prices. Press 0 to speak to our office.'],
        'yi' => ['type' => 'tts', 'text' => 'הויפט מעני. דריקט 1 צו הערן אייערע אבאנעמענטן. דריקט 2 צו טוישן א דעליווערי אדרעס. דריקט 3 צו טוישן אויטא ריניו. דריקט 4 פאר ריניו פרייזן. דריקט 0 צו רעדן מיט אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'תפריט ראשי. לחץ 1 לשמוע את המנויים שלך. לחץ 2 לשינוי כתובת משלוח. לחץ 3 לשינוי חידוש אוטומטי. לחץ 4 למחירי חידוש. לחץ 0 לדבר עם המשרד שלנו.'],
    ],
    'subscriptions_header' => [
        'en' => ['type' => 'tts', 'text' => 'You have {count} subscriptions.'],
        'yi' => ['type' => 'tts', 'text' => 'איר האט {count} אבאנעמענטן.'],
        'he' => ['type' => 'tts', 'text' => 'יש לך {count} מנויים.'],
    ],
    'subscription_select' => [
        'en' => ['type' => 'tts', 'text' => 'Press the number of the subscription you want.'],
        'yi' => ['type' => 'tts', 'text' => 'דריקט דעם נומער פון דעם אבאנעמענט וואס איר ווילט.'],
        'he' => ['type' => 'tts', 'text' => 'לחץ את מספר המנוי שברצונך.'],
    ],
    'subscription_detail' => [
        'en' => ['type' => 'tts', 'text' => 'Subscription {plan}. Status {status}. From {start} to {end}. Delivery address: {address}. Auto renew is {auto_renew}. Card on file ends in {card}.'],
        'yi' => ['type' => 'tts', 'text' => 'אבאנעמענט {plan}. סטאטוס {status}. פון {start} ביז {end}. דעליווערי אדרעס: {address}. אויטא ריניו איז {auto_renew}. קארט אויף רעקארד ענדיגט מיט {card}.'],
        'he' => ['type' => 'tts', 'text' => 'מנוי {plan}. סטטוס {status}. מ-{start} עד {end}. כתובת משלוח: {address}. חידוש אוטומטי: {auto_renew}. כרטיס רשום מסתיים ב-{card}.'],
    ],
    'subscription_not_found' => [
        'en' => ['type' => 'tts', 'text' => 'I could not find that subscription.'],
        'yi' => ['type' => 'tts', 'text' => 'איך האב נישט געפונען דעם אבאנעמענט.'],
        'he' => ['type' => 'tts', 'text' => 'לא מצאתי את המנוי הזה.'],
    ],
    'no_subscriptions' => [
        'en' => ['type' => 'tts', 'text' => 'You have no subscriptions on this account.'],
        'yi' => ['type' => 'tts', 'text' => 'איר האט קיין אבאנעמענטן אויף דעם קאנטא.'],
        'he' => ['type' => 'tts', 'text' => 'אין לך מנויים בחשבון זה.'],
    ],
    'address_start' => [
        'en' => ['type' => 'tts', 'text' => 'We will change the delivery address. Please say the new address when asked.'],
        'yi' => ['type' => 'tts', 'text' => 'מיר וועלן טוישן די דעליווערי אדרעס. ביטע זאגט די נייע אדרעס ווען געפרעגט.'],
        'he' => ['type' => 'tts', 'text' => 'נשנה את כתובת המשלוח. נא לומר את הכתובת החדשה כשיתבקש.'],
    ],
    'address_zip_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please enter the 5 digit zip code.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע אריין דעם 5 שטעליגן זיפ קאוד.'],
        'he' => ['type' => 'tts', 'text' => 'נא להזין את קוד המיקוד בן 5 הספרות.'],
    ],
    'address_line1_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please say the street address.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע זאגט די גאס אדרעס.'],
        'he' => ['type' => 'tts', 'text' => 'נא לומר את כתובת הרחוב.'],
    ],
    'address_line2_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please say the apartment or suite, or say skip.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע זאגט דעם אפארטמענט אדער סוויט, אדער זאגט סקיפ.'],
        'he' => ['type' => 'tts', 'text' => 'נא לומר את מספר הדירה או הסוויטה, או לומר דלג.'],
    ],
    'address_city_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please say the city.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע זאגט די שטאט.'],
        'he' => ['type' => 'tts', 'text' => 'נא לומר את העיר.'],
    ],
    'address_state_prompt' => [
        'en' => ['type' => 'tts', 'text' => 'Please say the state.'],
        'yi' => ['type' => 'tts', 'text' => 'ביטע זאגט דעם שטאט.'],
        'he' => ['type' => 'tts', 'text' => 'נא לומר את המדינה.'],
    ],
    'address_confirm' => [
        'en' => ['type' => 'tts', 'text' => 'The new address is {address}. To confirm, press 1. To change it again, press 2. To cancel, press 3.'],
        'yi' => ['type' => 'tts', 'text' => 'די נייע אדרעס איז {address}. צו באשטעטיגן דריקט 1. צו טוישן נאכאמאל דריקט 2. צו אפברעכן דריקט 3.'],
        'he' => ['type' => 'tts', 'text' => 'הכתובת החדשה היא {address}. לאישור לחץ 1. לשינוי שוב לחץ 2. לביטול לחץ 3.'],
    ],
    'address_done' => [
        'en' => ['type' => 'tts', 'text' => 'Your delivery address has been updated. {warnings}'],
        'yi' => ['type' => 'tts', 'text' => 'אייער דעליווערי אדרעס איז אפדעיט געווארן. {warnings}'],
        'he' => ['type' => 'tts', 'text' => 'כתובת המשלוח עודכנה. {warnings}'],
    ],
    'address_failed' => [
        'en' => ['type' => 'tts', 'text' => 'We could not change the address. {message}'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן נישט געקענט טוישן די אדרעס. {message}'],
        'he' => ['type' => 'tts', 'text' => 'לא הצלחנו לשנות את הכתובת. {message}'],
    ],
    'auto_renew_current' => [
        'en' => ['type' => 'tts', 'text' => 'Auto renew is currently {status}.'],
        'yi' => ['type' => 'tts', 'text' => 'אויטא ריניו איז יעצט {status}.'],
        'he' => ['type' => 'tts', 'text' => 'חידוש אוטומטי הוא כעת {status}.'],
    ],
    'auto_renew_menu' => [
        'en' => ['type' => 'tts', 'text' => 'To turn auto renew on, press 1. To turn it off, press 2. To go back, press 3.'],
        'yi' => ['type' => 'tts', 'text' => 'צו איינשליסן אויטא ריניו דריקט 1. צו אויסשליסן דריקט 2. צו גיין צוריק דריקט 3.'],
        'he' => ['type' => 'tts', 'text' => 'להפעלת חידוש אוטומטי לחץ 1. לכיבוי לחץ 2. לחזרה לחץ 3.'],
    ],
    'auto_renew_done' => [
        'en' => ['type' => 'tts', 'text' => 'Auto renew is now {status}. {warnings}'],
        'yi' => ['type' => 'tts', 'text' => 'אויטא ריניו איז יעצט {status}. {warnings}'],
        'he' => ['type' => 'tts', 'text' => 'חידוש אוטומטי הוא כעת {status}. {warnings}'],
    ],
    'auto_renew_failed' => [
        'en' => ['type' => 'tts', 'text' => 'We could not change auto renew. {message}'],
        'yi' => ['type' => 'tts', 'text' => 'מיר האבן נישט געקענט טוישן אויטא ריניו. {message}'],
        'he' => ['type' => 'tts', 'text' => 'לא הצלחנו לשנות חידוש אוטומטי. {message}'],
    ],
    'renewal_detail' => [
        'en' => ['type' => 'tts', 'text' => 'To renew the {plan} plan, the price is {price} {currency}. It would run from {start} to {end}. {warnings} To renew, please call our office.'],
        'yi' => ['type' => 'tts', 'text' => 'צו ריניו דעם {plan} פלאן איז דער פרייז {price} {currency}. עס וואלט געלויפן פון {start} ביז {end}. {warnings} צו ריניו ביטע רופט אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'כדי לחדש את תוכנית {plan}, המחיר הוא {price} {currency}. זה יפעל מ-{start} עד {end}. {warnings} כדי לחדש, נא להתקשר למשרד שלנו.'],
    ],
    'renewal_no_card' => [
        'en' => ['type' => 'tts', 'text' => 'There is no card on this subscription. To renew, please call our office.'],
        'yi' => ['type' => 'tts', 'text' => 'עס איז קיין קארט אויף דעם אבאנעמענט. צו ריניו ביטע רופט אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'אין כרטיס על מנוי זה. כדי לחדש, נא להתקשר למשרד שלנו.'],
    ],
    'sub_action_menu' => [
        'en' => ['type' => 'tts', 'text' => 'Press 1 to change the delivery address. Press 2 to change auto renew. Press 3 for renewal prices. Press 4 to go back to the main menu.'],
        'yi' => ['type' => 'tts', 'text' => 'דריקט 1 צו טוישן די דעליווערי אדרעס. דריקט 2 צו טוישן אויטא ריניו. דריקט 3 פאר ריניו פרייזן. דריקט 4 צו גיין צוריק צום הויפט מעני.'],
        'he' => ['type' => 'tts', 'text' => 'לחץ 1 לשינוי כתובת משלוח. לחץ 2 לשינוי חידוש אוטומטי. לחץ 3 למחירי חידוש. לחץ 4 לחזרה לתפריט הראשי.'],
    ],
    'back_menu' => [
        'en' => ['type' => 'tts', 'text' => 'Press 1 to go back to the main menu. Press 0 to speak to our office.'],
        'yi' => ['type' => 'tts', 'text' => 'דריקט 1 צו גיין צוריק צום הויפט מעני. דריקט 0 צו רעדן מיט אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'לחץ 1 לחזרה לתפריט הראשי. לחץ 0 לדבר עם המשרד שלנו.'],
    ],
    'invalid_input' => [
        'en' => ['type' => 'tts', 'text' => 'Sorry, I did not understand. Please try again.'],
        'yi' => ['type' => 'tts', 'text' => 'סארי, איך האב נישט פארשטאנען. ביטע פרואווט נאכאמאל.'],
        'he' => ['type' => 'tts', 'text' => 'סליחה, לא הבנתי. נא לנסות שוב.'],
    ],
    'transfer_to_office' => [
        'en' => ['type' => 'tts', 'text' => 'I will transfer you to our office. Please hold.'],
        'yi' => ['type' => 'tts', 'text' => 'איך וועל אייך אריבערפירן צו אונזער אפיס. ביטע האלטט.'],
        'he' => ['type' => 'tts', 'text' => 'אעביר אותך למשרד שלנו. נא להמתין.'],
    ],
    'session_expired' => [
        'en' => ['type' => 'tts', 'text' => 'Your session has expired. We need to verify you again.'],
        'yi' => ['type' => 'tts', 'text' => 'אייער סעסיע איז אויסגעלאפן. מיר דארפן אייך נאכאמאל פאריפיצירן.'],
        'he' => ['type' => 'tts', 'text' => 'ההפעלה שלך פגה. עלינו לאמת אותך שוב.'],
    ],
    'error_generic' => [
        'en' => ['type' => 'tts', 'text' => 'Something went wrong. I will transfer you to our office.'],
        'yi' => ['type' => 'tts', 'text' => 'עפעס איז שיף געגאנגען. איך וועל אייך אריבערפירן צו אונזער אפיס.'],
        'he' => ['type' => 'tts', 'text' => 'משהו השתבש. אעביר אותך למשרד שלנו.'],
    ],
    'goodbye' => [
        'en' => ['type' => 'tts', 'text' => 'Thank you for calling Dee Voch. Goodbye.'],
        'yi' => ['type' => 'tts', 'text' => 'א דאנק פארן רופן צו דעם פֿאָליטישן. אויף ווידערזען.'],
        'he' => ['type' => 'tts', 'text' => 'תודה שקראתם לדע וואך. להתראות.'],
    ],
];
