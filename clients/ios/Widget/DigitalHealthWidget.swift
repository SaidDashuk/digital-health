import SwiftUI
import WidgetKit

struct StatusEntry: TimelineEntry {
    let date: Date
    let snapshot: WidgetSummary
}

struct StatusTimeline: TimelineProvider {
    func placeholder(in context: Context) -> StatusEntry {
        StatusEntry(date: .now, snapshot: WidgetSummary(down: 0, updatedAt: .now))
    }

    func getSnapshot(in context: Context, completion: @escaping (StatusEntry) -> Void) {
        completion(StatusEntry(date: .now, snapshot: .read()))
    }

    func getTimeline(in context: Context, completion: @escaping (Timeline<StatusEntry>) -> Void) {
        let entry = StatusEntry(date: .now, snapshot: .read())
        completion(Timeline(entries: [entry], policy: .after(.now.addingTimeInterval(1800))))
    }
}

struct WidgetBody: View {
    let entry: StatusEntry

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            Label("Digital Health", systemImage: "waveform.path.ecg")
                .font(.headline)
            if let at = entry.snapshot.updatedAt {
                Text("Сбоев · \(entry.snapshot.down)").font(.title3).bold()
                Text(at.formatted(date: .numeric, time: .shortened)).font(.caption)
            } else {
                Text("Откройте приложение").font(.caption)
            }
        }
        .padding()
        .foregroundStyle(.white)
        .frame(maxWidth: .infinity, maxHeight: .infinity, alignment: .leading)
        .modifier(WidgetSurface())
    }
}

private struct WidgetSurface: ViewModifier {
    func body(content: Content) -> some View {
        if #available(iOSApplicationExtension 17.0, *) {
            content.containerBackground(Color(red: 0.04, green: 0.32, blue: 0.25), for: .widget)
        } else {
            content.background(Color(red: 0.04, green: 0.32, blue: 0.25))
        }
    }
}

@main
struct DigitalHealthWidget: Widget {
    var body: some WidgetConfiguration {
        StaticConfiguration(kind: WidgetSummary.kind, provider: StatusTimeline()) { entry in
            WidgetBody(entry: entry)
        }
        .configurationDisplayName("Digital Health")
        .description("Число сбоев и время обновления статусов.")
        .supportedFamilies([.systemSmall, .systemMedium])
    }
}
