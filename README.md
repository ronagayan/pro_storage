# מחסן משטחים Promaker

אפליקציית ווב לניהול משטחי פילמנט במחסן: מפת 7 הסגמנטים, החלפה וגרירה של משטחים, גריד קרטונים בכל משטח, וקליטת רשימת אריזה מתמונה או מ-PDF.
כל העובדים רואים את אותו מלאי ומתעדכנים בזמן אמת. הכניסה היא עם שם וקוד צוות משותף.

הנתונים נשמרים ב-Supabase והאתר יושב ב-Netlify. ההתקנה נעשית פעם אחת וכל השלבים בחינם.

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
5. **Project Settings ← API** (או **Data API**): מעתיקים שני ערכים:
   - **Project URL**, למשל `https://abcd1234.supabase.co`
   - המפתח הציבורי: **anon public**, או **Publishable key** בפרויקטים חדשים.
     את המפתח `service_role` / `secret` לא מעתיקים לשום מקום.

## 2. Netlify: האתר

1. ב-[app.netlify.com](https://app.netlify.com) ← **Add new site ← Import an existing project ← GitHub** ← בוחרים את הריפו `pro_storage`, וב-**Branch to deploy** בוחרים **`netlify`**. הענף `main` שומר את גרסת ה-PHP הקודמת, ולא נוגעים בו.
2. הגדרות הבנייה נקראות אוטומטית מ-`netlify.toml`, ואין צורך לשנות אותן.
3. **Site configuration ← Environment variables** ← מוסיפים:
   | Key | Value |
   |---|---|
   | `SUPABASE_URL` | ה-Project URL מסעיף 1.5 |
   | `SUPABASE_ANON_KEY` | המפתח הציבורי מסעיף 1.5 |
4. **Deploys ← Trigger deploy ← Deploy site**.
5. אפשר לשנות את כתובת האתר ב-**Domain management** (למשל `promaker-stock.netlify.app`).

מעכשיו כל push לענף `netlify` מעלה גרסה חדשה לבד.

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
| `netlify.toml`, `build-config.js` | בנייה ב-Netlify: יוצרים את `config.js` ממשתני הסביבה |
| `config.example.js` | דוגמה להרצה מקומית |
