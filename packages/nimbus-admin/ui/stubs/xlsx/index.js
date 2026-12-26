// The admin never exports spreadsheets: vite.config.js replaces fast-crud's export chunk, so
// nothing imports this module. It only keeps SheetJS out of node_modules.
module.exports = {};
