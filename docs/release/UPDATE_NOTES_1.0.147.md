# FOODEX 1.0.147 Dashboard Update Notes

- **FreeTDS Cursor Safety (`SQLSTATE 24000`)**: Closes and unsets every `PDOStatement` cursor across `ArkanSafeReadQueryExecutor` and `ArkanDirectSqlSource`.
- **Exclusive Stock Location Identity**: Enforces strict `IsCarTrans` → `wh_Cars` / `wh_Stores` mapping in `ArkanCurrentStockSync` and `ArkanOperationalSync`.
- **Automatic Post-Update Convergence**: Automatically converges shared-hosting `queue=sync`, scheduler path, driver caches, and 1-minute delta polling after update without manual terminal steps.
