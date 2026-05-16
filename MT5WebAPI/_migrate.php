const path = require('path');
const dbPath = path.join(__dirname, 'Data', 'mt5app.db');

let Database;
try { Database = require('better-sqlite3'); } catch(e) {
    // fallback: use built-in child_process with dotnet
}

if (Database) {
    const db = new Database(dbPath);
    db.exec('ALTER TABLE CopyTradeConfigs ADD COLUMN AdminFeePercent INTEGER NOT NULL DEFAULT 50');
    console.log('AdminFeePercent column added');
    db.close();
} else {
    console.log('better-sqlite3 not available, trying alternative...');
}
