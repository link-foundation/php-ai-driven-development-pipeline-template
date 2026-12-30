//! UTC dates for release headings in both changelog writers.

pub fn format_date(timestamp: jiff::Timestamp) -> String {
    timestamp.strftime("%Y-%m-%d").to_string()
}

#[test]
fn release_date_uses_utc_across_midnight() {
    let instant = "2027-01-01T01:02:03+02:00".parse().unwrap();
    assert_eq!(format_date(instant), "2026-12-31");
}
