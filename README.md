# מחסן משטחים Promaker

אפליקציית ווב לניהול משטחי פילמנט במחסן: מפת 7 התאים, החלפה וגרירה של משטחים, גריד קרטונים בכל משטח, וקליטת רשימת אריזה מתמונה או מ-PDF.
**קליטת משלוח:** בקליטה לוחצים על "📄 רשימת אריזה" ומעלים את ה-PDF. לכל Pallet ברשימה נוצר משטח בקליטה: בוחרים לו תגית וסוג, הקרטונים מסתדרים בגריד לבד, ומשם גוררים למקום. Pallet שכבר נקלט מסומן ומדולג.

כל העובדים רואים את אותו מלאי ומתעדכנים בזמן אמת. הכניסה היא עם שם וקוד צוות משותף.

הנתונים נשמרים ב-Supabase והאתר יושב ב-GitHub Pages. ההתקנה נעשית פעם אחת וכל השלבים בחינם.

כתובת האתר: **https://ronagayan.github.io/pro_storage/**

---

## 1. Supabase: בסיס הנתונים

1. נכנסים ל-[supabase.com](https://supabase.com) ← **New project**. בוחרים שם (למשל `promaker-stock`), סיסמה לבסיס הנתונים ואזור **Frankfurt (eu-central-1)**.
2. **Authentication ← Sign In / Providers**: מדליקים את **Allow anonymous sign-ins** ושומרים.
3. **SQL Editor ← New query**: מדביקים את כל התוכן של `supabase/setup.sql` ולוחצים **Run**.
4. באותו מסך מריצים שאילתה נוספת עם קוד הצוות שתבחרו:
   ```sql
   select public.set_team_code('הקוד-שלכם');
   ```
   כדי להחליף את הקוד בעתיד מריצים את אותה שורה עם קוד חדש. מי שכבר נכנס נשאר מחובר.
5. לוחצים על כפתור **Connect** בראש הפרויקט (או **Project Settings ← Data API** ו-**API Keys**), ומעתיקים שני ערכים:
   - **Project URL**, למשל `https://abcd1234.supabase.co`
   - המפתח הציבורי: **Publishable key** (מתחיל ב-`sb_publishable_`). מפתחות anon הישנים יוצאים משימוש בסוף 2026.
     את המפתח `service_role` / `secret` לא מעתיקים לשום מקום.

## 2. GitHub Pages: האתר

את ההגדרות האלה עושים מהחשבון **ronagayan**, הבעלים של הריפו. לשותף אין גישה להגדרות ול-Secrets.

1. **Settings ← General** ← בתחתית, Danger Zone ← **Change visibility ← Public**.
   הקוד גלוי לכולם, אבל אין בו סודות. המלאי עצמו מוגן בקוד הצוות ובהרשאות של Supabase.
2. **Settings ← Pages** ← תחת Build and deployment, ב-**Source** בוחרים **GitHub Actions**.
3. **Settings ← Secrets and variables ← Actions ← New repository secret**, ומוסיפים שניים:
   | Name | Secret |
   |---|---|
   | `SUPABASE_URL` | ה-Project URL מסעיף 1.5 |
   | `SUPABASE_ANON_KEY` | המפתח הציבורי מסעיף 1.5 |
4. **Actions ← Deploy to GitHub Pages ← Run workflow**. אחרי בערך דקה האתר עולה בכתובת שלמעלה.

מעכשיו כל push לענף `main` מעלה גרסה חדשה לבד. גרסת ה-PHP הקודמת שמורה בענף `php-legacy`.

## 3. כניסת עובדים

שולחים לעובדים את הכתובת ואת קוד הצוות. כל עובד מקליד את השם שלו ואת הקוד פעם אחת בכל טלפון.
בטלפון אפשר להוסיף את האתר למסך הבית: באנדרואיד דרך תפריט Chrome ← "הוספה למסך הבית", ובאייפון דרך כפתור השיתוף ← "הוספה למסך הבית".

---

## הערות

- **קוד הצוות** נשמר מוצפן (bcrypt). אחרי ניסיון שגוי יש השהיה של שנייה, כדי להקשות על ניחוש.
- **הרשאות**: רק מי שנכנס עם הקוד יכול לקרוא ולשנות משטחים, תמונות ורשימות אריזה (Row Level Security).
- **תמונות ו-PDF** נשמרים ב-bucket פרטי בשם `photos`, ונפתחים בקישור זמני.
- **הסרת עובד**: ב-Supabase ← Table Editor ← `members` ← מוחקים את השורה שלו. אם רוצים לחסום את כולם, מחליפים גם את הקוד.
- **גיבוי**: ב-Supabase ← Table Editor ← `pallets` ← Export to CSV. כל משטח נשמר כשורה עם עמודת JSON.
- **הרצה מקומית**: מעתיקים את `config.example.js` ל-`config.js`, ממלאים את הערכים ומריצים `python3 -m http.server`.
- **זיהוי טקסט מתמונה ו-PDF** רץ בתוך הדפדפן (tesseract.js ו-pdf.js, בתיקייה `ocr/`), בלי שירות חיצוני ובלי עלות.
- **בפרויקט Supabase בחינם** הפרויקט נכנס להשהיה אחרי שבוע בלי שימוש. במחסן פעיל זה לא אמור לקרות, ואם קרה, לוחצים **Restore** בלוח הבקרה.

## קבצים

| קובץ | מה יש בו |
|---|---|
| `index.html` | האפליקציה כולה |
| `ocr/` | מנועי זיהוי הטקסט וה-PDF |
| `supabase/setup.sql` | טבלאות, הרשאות, קוד צוות ואחסון תמונות |
| `.github/workflows/pages.yml`, `build-config.js` | העלאה ל-GitHub Pages: יוצרים את `config.js` מה-Secrets |
| `config.example.js` | דוגמה להרצה מקומית |
