import SwiftUI

struct LoginView: View {
    @EnvironmentObject var api: API
    /// Shown above the open app after the server refused the session (see ReauthPresenter):
    /// the same account signs in again and carries on where it was.
    var reauth = false
    @State private var email = ""
    /// The organisation's web address, asked for only by a build that names no server (4.6.0).
    @State private var serverAddress = UserDefaults.standard.string(forKey: API.serverKey) ?? ""
    /// Not while signing in again to the same account: the session belongs to its server.
    private var asksForServer: Bool { API.builtInServer == nil && !reauth }
    /// The sign-in line this build sets (CMS_SIGNIN_TITLE), else the app's name.
    private var signInTitle: String {
        let t = (Bundle.main.object(forInfoDictionaryKey: "CMSSignInTitle") as? String ?? "").trimmingCharacters(in: .whitespaces)
        if !t.isEmpty && !t.contains("$(") { return t }
        return Bundle.main.object(forInfoDictionaryKey: "CFBundleDisplayName") as? String ?? "Case Management"
    }
    @State private var password = ""
    @State private var code = ""
    @State private var awaitingCode = false
    @State private var totpAvailable = false
    /// False when the server could not send the code email (the account has an authenticator app).
    @State private var emailSent = true
    /// The account signs in with its authenticator app only (4.27.0): nothing is emailed, so
    /// the code step says so and offers no new emailed code.
    @State private var totpRequired = false
    /// How long the emailed code works, when the server says (nil: not reported).
    @State private var codeMinutes: Int?
    /// From the password step; sent back with the code so the server knows it is this sign-in.
    @State private var loginChallenge: String?
    @State private var busy = false
    @State private var error: String?
    /// Set after "Send a new code" worked, so the screen says that the earlier code is gone.
    @State private var resentNotice: String?
    @State private var confirmingSignOut = false
    /// Offline entries saved for another server that signing in to this one would remove
    /// (4.27.0): asked about first, saying how many. Nil when nothing is being asked.
    @State private var serverChange: ServerChange?
    /// The server the person agreed to sign in to despite those entries.
    @State private var confirmedServer: String?

    private struct ServerChange {
        let entries: Int
        let drafts: Int
        let prepared: Int
        /// Session recordings on this iPhone (4.40.0): they go too.
        var recordings = 0
        let from: String
        let to: URL
        /// 4.39.0: asked before Sign in with Microsoft, which goes on with that once agreed.
        var microsoft = false

        /// "2 offline entries, 1 draft and 1 document prepared to sign", naming only what is there.
        var what: String {
            func n(_ count: Int, _ one: String, _ many: String) -> String? { count == 0 ? nil : "\(count) \(count == 1 ? one : many)" }
            let parts = [n(entries, "offline entry", "offline entries"), n(drafts, "unsent draft", "unsent drafts"),
                         n(prepared, "document prepared to sign", "documents prepared to sign"),
                         n(recordings, "session recording", "session recordings")].compactMap { $0 }
            return parts.count > 1 ? parts.dropLast().joined(separator: ", ") + " and " + parts.last! : parts.joined()
        }
        var total: Int { entries + drafts + prepared + recordings }
    }
    /// Whether the website offers Sign in with Microsoft (sign_in_options, 4.36.0): such a person
    /// may have no password here, so the sign-in step says how to get one. False when unknown.
    @State private var microsoftOnWebsite = false
    /// 4.39.0: the server also takes Sign in with Microsoft from the app (sign_in_options says
    /// microsoft_app). An older server leaves this false and keeps the 4.36.0 line.
    @State private var microsoftInApp = false
    @State private var microsoftBusy = false
    /// 4.39.0: the pending Microsoft sign-in, kept in memory only and cleared after one use.
    @State private var pendingVerifier: String?
    @State private var pendingState: String?
    @State private var microsoftBrowser = MicrosoftBrowser()
    @AccessibilityFocusState private var microsoftButtonFocused: Bool
    /// 4.39.0 review (I5): the typed address the sign-in options were read for (a build that
    /// asks for the server); the button waits until they are read for the address now typed.
    @State private var optionsAddress: String?
    /// The options on screen belong to the server signing in now.
    private var optionsCurrent: Bool { !asksForServer || optionsAddress == serverAddress }
    /// 4.39.0: the Microsoft button, only when the server takes it from the app, for this
    /// address, and (I6) this app's id is one the server accepts.
    private var showsMicrosoftButton: Bool {
        microsoftInApp && optionsCurrent && MicrosoftSignIn.appIdIsValid(MicrosoftSignIn.appId)
    }
    // Keyboard and VoiceOver focus for the code field, so the step change isn't silent.
    @FocusState private var codeFieldFocused: Bool
    /// The Mac's Start over: focus goes to the first field of the sign-in step (4.41.0).
    /// 4.44.0: also the password, where Return in the email field goes on the Mac.
    enum FirstField: Hashable { case server, email, password }
    @FocusState private var firstFieldFocused: FirstField?
    @AccessibilityFocusState private var firstFieldVoiceOverFocused: FirstField?
    @AccessibilityFocusState private var codeFieldVoiceOverFocused: Bool

    /// The code's digits only: a code pasted as "123 456" or with a trailing newline still
    /// counts as six digits (the server strips everything else too).
    private var codeDigits: String { code.filter { $0.isASCII && $0.isNumber } }

    private var codeInstruction: String {
        if totpRequired { return "Enter the 6-digit code from your authenticator app." }
        if !emailSent {
            return "The code email could not be sent. Enter the 6-digit code from your authenticator app."
        }
        let lead = totpAvailable
            ? "Enter the 6-digit code from your email or authenticator app."
            : "We emailed you a 6-digit code."
        let expiry = codeMinutes.map { "The emailed code works for \($0) minute\($0 == 1 ? "" : "s") after it is sent." }
            ?? "The emailed code works for a limited time after it is sent."
        return "\(lead) \(expiry) If it has run out, choose Send a new code."
    }

    private var reauthExplanation: String {
        let who = api.userName.isEmpty ? "the same account" : api.userName
        return "Your session ended, so sign in again to carry on. Sign in as \(who): your open screens and anything you typed are kept, and anything you were saving is sent once you are signed in. Signing in as someone else closes them without saving."
    }

    private var title: String {
        if awaitingCode { return "Enter your code" }
        return reauth ? "Sign in again" : "Sign in"
    }

    var body: some View {
        RoutedStack {
            ScrollView {
                VStack(alignment: .leading, spacing: 20) {
                    ZStack {
                        Circle()
                            .stroke(Color.white, lineWidth: 9)
                            .frame(width: 74, height: 74)
                        Circle()
                            .fill(Color.brandTeal)
                            .frame(width: 16, height: 16)
                            .offset(y: -37)
                    }
                    .frame(maxWidth: .infinity)
                    .padding(28)
                    .background(Color.brandFill, in: RoundedRectangle(cornerRadius: 24))
                    .accessibilityHidden(true)

                    // The screen's only heading (the navigation bar is hidden), so the Headings
                    // rotor finds it and says which step this is.
                    Text(title)
                        .font(.largeTitle.bold())
                        .accessibilityAddTraits(.isHeader)

                    if let error {
                        ErrorBanner(message: error)
                    } else if let notice = api.sessionNotice, !awaitingCode, !reauth {
                        // Why the app came back here by itself (announced once, below).
                        Label(notice, systemImage: "exclamationmark.circle")
                            .font(.callout.weight(.medium))
                            .frame(maxWidth: .infinity, alignment: .leading)
                            .padding(12)
                            .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                    }
                    if reauth && !awaitingCode {
                        Label(reauthExplanation, systemImage: "exclamationmark.circle")
                            .font(.callout.weight(.medium))
                            .frame(maxWidth: .infinity, alignment: .leading)
                            .padding(12)
                            .background(.tileFill, in: RoundedRectangle(cornerRadius: 10))
                    }

                    if !awaitingCode {
                        Text(signInTitle)
                            .foregroundStyle(Color.secondaryText)
                        if asksForServer {
                            SignInField(label: "Your organisation's web address") {
                                TextField("Your organisation's web address", text: $serverAddress)
                                    .focused($firstFieldFocused, equals: .server)
                                    .accessibilityFocused($firstFieldVoiceOverFocused, equals: .server)
                                    .textContentType(.URL)
                                    .keyboardType(.URL)
                                    .textInputAutocapitalization(.never)
                                    .autocorrectionDisabled()
                            }
                        }
                        SignInField(label: "Email address") {
                            TextField("Email address", text: $email)
                                .focused($firstFieldFocused, equals: .email)
                                .accessibilityFocused($firstFieldVoiceOverFocused, equals: .email)
                                .textContentType(.username)
                                .keyboardType(.emailAddress)
                                .textInputAutocapitalization(.never)
                                .autocorrectionDisabled()
                                // 4.44.0, on the Mac: Return goes on to the password, or signs
                                // in when it is already typed.
                                .onMac { $0.onSubmit { if password.isEmpty { firstFieldFocused = .password } else { submitLogin() } } }
                        }
                        SignInField(label: "Password") {
                            SecureField("Password", text: $password)
                                .textContentType(.password)
                                .focused($firstFieldFocused, equals: .password)
                                // 4.44.0, on the Mac: Return in the password signs in.
                                .onMac { $0.onSubmit { submitLogin() } }
                        }
                        Button(action: { Task { await login() } }) {
                            BusyLabel(title: "Continue", busy: busy)
                        }
                        .buttonStyle(.borderedProminent)
                        .controlSize(.largeTarget)
                        .onBrandLabel()
                        .disabled(busy || microsoftBusy || email.isEmpty || password.isEmpty)
                        // 4.44.0: the Mac's default button (Return), which Tab alone never reaches.
                        .onMac { $0.keyboardShortcut(.defaultAction) }
                        .accessibilityLabel("Continue")
                        .accessibilityValue(busy ? "Signing in" : "")
                        // 4.39.0: below the password sign-in, as on the website's sign-in page.
                        if showsMicrosoftButton {
                            Button(action: { Task { await signInWithMicrosoft() } }) {
                                BusyLabel(title: "Sign in with Microsoft", busy: microsoftBusy)
                            }
                            .borderedButton()
                            .controlSize(.largeTarget)
                            .disabled(busy || microsoftBusy)
                            .accessibilityLabel("Sign in with Microsoft")
                            .accessibilityValue(microsoftBusy ? "Signing in" : "")
                            .accessibilityFocused($microsoftButtonFocused)
                        }
                        Link(destination: URL(string: "forgot.php", relativeTo: API.base)!.absoluteURL) {
                            Text("Forgot your password? Reset it on the website")
                                .frame(maxWidth: .infinity, minHeight: 44)
                                .contentShape(Rectangle())
                        }
                        .helpInLabel(Platform.isMac ? "Opens the website in your browser." : "Opens the website in Safari.",
                                     label: "Forgot your password? Reset it on the website")
                        if microsoftOnWebsite && optionsCurrent && !showsMicrosoftButton {
                            Text("Signed in with Microsoft on the website? Set a password with Forgot your password first.")
                                .font(.callout)
                                .multilineTextAlignment(.center)
                                .fixedSize(horizontal: false, vertical: true)
                        }
                        // How the server signed in to here handles personal information, readable
                        // before signing in.
                        Link(destination: URL(string: "privacy.php", relativeTo: API.base)!.absoluteURL) {
                            Text("Privacy policy")
                                .frame(maxWidth: .infinity, minHeight: 44)
                                .contentShape(Rectangle())
                        }
                        .helpInLabel(Platform.isMac ? "Opens the website in your browser." : "Opens the website in Safari.", label: "Privacy policy")
                    } else {
                        Text(codeInstruction)
                            .foregroundStyle(Color.secondaryText)
                            .fixedSize(horizontal: false, vertical: true)
                        if let resentNotice {
                            Text(resentNotice)
                                .font(.callout.weight(.medium))
                        }
                        SignInField(label: "6-digit code") {
                            TextField("6-digit code", text: $code)
                                .textContentType(.oneTimeCode)
                                .keyboardType(.numberPad)
                                .font(.title2.monospaced())
                                .focused($codeFieldFocused)
                                .accessibilityFocused($codeFieldVoiceOverFocused)
                                // 4.44.0, on the Mac: Return in the code verifies it.
                                .onMac { $0.onSubmit { submitCode() } }
                                // No hint (4.30.0): the instruction is said once, after focus
                                // lands here (focusCodeField), and is the text above the field.
                        }
                        Button(action: { Task { await verify() } }) {
                            BusyLabel(title: "Verify and sign in", busy: busy)
                        }
                        .buttonStyle(.borderedProminent)
                        .controlSize(.largeTarget)
                        .onBrandLabel()
                        .disabled(busy || codeDigits.count != 6)
                        .onMac { $0.keyboardShortcut(.defaultAction) }
                        .accessibilityLabel("Verify and sign in")
                        .accessibilityValue(busy ? "Working" : "")
                        // A fresh code without typing the password again (it is still held here).
                        // Not for an authenticator-app account: no code is emailed to it.
                        if !totpRequired {
                            Button { Task { await resend() } } label: {
                                Text("Send a new code").frame(maxWidth: .infinity)
                            }
                            .borderedButton()
                            .controlSize(.largeTarget)
                            .disabled(busy)
                            .helpInLabel("Sends a new code to your email. The earlier code stops working.", label: "Send a new code")
                        }
                        Button {
                            awaitingCode = false
                            code = ""
                            password = ""
                            loginChallenge = nil
                            error = nil
                            resentNotice = nil
                            // This button is gone with the code step, and the move off it cut an
                            // announcement short: say the new step once VoiceOver has settled,
                            // and start it at the top of the sign-in screen.
                            Task {
                                try? await Task.sleep(nanoseconds: 500_000_000)
                                guard !awaitingCode else { return }
                                #if os(macOS)
                                // The Mac has no screen-changed move: VoiceOver and the keyboard
                                // go to the email field, then the step is said.
                                firstFieldFocused = asksForServer ? .server : .email
                                firstFieldVoiceOverFocused = asksForServer ? .server : .email
                                #endif
                                A11y.screenChanged(saying: "Sign in. Enter your email address and password.")
                            }
                        } label: {
                            Text("Start over").frame(maxWidth: .infinity)
                        }
                        .borderedButton()
                        .controlSize(.largeTarget)
                        .disabled(busy)
                        .helpInLabel("Goes back to the email address and password.", label: "Start over")
                    }
                    if reauth {
                        Button(role: .destructive) { confirmingSignOut = true } label: {
                            Text("Sign out instead").frame(maxWidth: .infinity)
                        }.destructiveTint()
                        .buttonStyle(.bordered)
                        .controlSize(.largeTarget)
                        .disabled(busy)
                    }
                }
                .padding(24)
            }
            .navigationBarHidden(true)
            .confirmationDialog("Sign out without signing in again?", isPresented: $confirmingSignOut,
                                titleVisibility: .visible) {
                Button("Sign out", role: .destructive) { api.signOut() }
                Button("Cancel", role: .cancel) {}
            } message: {
                Text(Platform.onDevice("Anything you have not saved is discarded. Entries already saved offline stay on this phone.")
                     + signOutRemoves(prepared: PreparedSignatures.all(owner: api.userId).count))
            }
            .alert("Offline entries are waiting", isPresented: Binding(get: { serverChange != nil },
                                                                     set: { if !$0 { serverChange = nil } }),
                   presenting: serverChange) { change in
                Button("Sign in to \(change.to.host ?? "the new server")", role: .destructive) {
                    confirmedServer = change.to.absoluteString
                    Task {
                        if change.microsoft {
                            // The sign-in sheet opens once this question has gone.
                            try? await Task.sleep(nanoseconds: 500_000_000)
                            await signInWithMicrosoft()
                        } else {
                            await login()
                        }
                    }
                }
                Button("Cancel", role: .cancel) {}
            } message: { change in
                Text(Platform.onDevice("This phone keeps \(change.what) for \(change.from), not sent yet. Signing in to \(change.to.host ?? "the new server") "
                     + "removes \(change.total == 1 ? "it" : "all of them") from this phone, for every account. "
                     + "To keep \(change.total == 1 ? "it" : "them"), cancel and sign in to \(change.from) instead."))
            }
        }
        .task(id: awaitingCode) {
            guard !awaitingCode else { return }
            await loadSignInOptions()
        }
        #if os(macOS)
        // 4.44.0: on the Mac the keyboard starts in the first empty field (the iPhone waits for
        // a tap, as before).
        .onAppear {
            guard !awaitingCode else { return }
            firstFieldFocused = asksForServer && serverAddress.isEmpty ? .server : (email.isEmpty ? .email : .password)
        }
        #endif
        // A build that asks for the server: asked again once a valid address is typed (as Android),
        // after a pause in typing.
        .task(id: serverAddress) {
            guard asksForServer, !awaitingCode else { return }
            try? await Task.sleep(nanoseconds: 600_000_000)
            guard !Task.isCancelled else { return }
            await loadSignInOptions()
        }
        .task {
            // An expired session swapped the whole app for this screen (or put this one above
            // it): say why, once, a beat after the switch so VoiceOver doesn't drop it while the
            // new screen settles.
            if reauth {
                try? await Task.sleep(nanoseconds: 1_000_000_000)
                if api.reauthRequired && !awaitingCode { announce(reauthExplanation) }
                return
            }
            guard let notice = api.sessionNotice else { return }
            try? await Task.sleep(nanoseconds: 800_000_000)
            if api.sessionNotice == notice { announce(notice) }
        }
    }

    /// sign_in_options needs no account: whether the website has Sign in with Microsoft. Any
    /// failure (an older server, no signal, no server chosen yet) leaves the line hidden.
    /// Sent with no account (no token goes to a server only typed so far), to the typed server
    /// in a build that asks for one, else to the app's server.
    private func loadSignInOptions() async {
        struct SignInOptions: Decodable {
            let ok: Bool; let microsoft: Bool
            /// 4.39.0 servers only.
            let microsoftApp: Bool?
            enum CodingKeys: String, CodingKey { case ok, microsoft, microsoftApp = "microsoft_app" }
        }
        let target = asksForServer ? API.apiURL(fromAddress: serverAddress) : API.base
        guard let target, var parts = URLComponents(url: target, resolvingAgainstBaseURL: false) else {
            microsoftOnWebsite = false; microsoftInApp = false
            return
        }
        parts.queryItems = [URLQueryItem(name: "action", value: "sign_in_options")]
        guard let url = parts.url else { microsoftOnWebsite = false; microsoftInApp = false; return }
        var request = URLRequest(url: url)
        API.identifyApp(&request)
        request.timeoutInterval = 15
        let typed = serverAddress
        let data = try? await API.session.data(for: request).0
        // A late reply for an address since changed is dropped.
        guard !asksForServer || typed == serverAddress else { return }
        let options = data.flatMap { try? JSONDecoder().decode(SignInOptions.self, from: $0) }
        microsoftOnWebsite = options?.ok == true && options?.microsoft == true
        microsoftInApp = microsoftOnWebsite && options?.microsoftApp == true
        optionsAddress = typed
    }

    private func apply(_ step: LoginStep) {
        totpAvailable = step.totpAvailable
        totpRequired = step.totpRequired
        emailSent = step.emailSent ?? true
        codeMinutes = step.codeExpiresMinutes.flatMap { $0 > 0 ? $0 : nil }
        loginChallenge = step.loginChallenge
    }

    /// Puts VoiceOver (and the keyboard) on the code field once the screen has settled, then
    /// says `message`, queued behind VoiceOver reading the field: said before the move, it
    /// was cut off by it (and the field's hint is not read when hints are turned off).
    private func focusCodeField(thenSay message: String) {
        Task {
            try? await Task.sleep(nanoseconds: 700_000_000)
            guard awaitingCode else { return }
            codeFieldFocused = true
            codeFieldVoiceOverFocused = true
            try? await Task.sleep(nanoseconds: 600_000_000)
            guard awaitingCode else { return }
            A11y.announce(message, queued: true)
        }
    }

    /// The typed server, made the app's server before signing in (a build that asks for one).
    /// False when it is not valid or the person is first asked about offline entries.
    /// Shared by the password sign-in and (4.39.0) Sign in with Microsoft.
    private func useTypedServer(microsoft: Bool) -> Bool {
        if asksForServer {
            // Kept before signing in, since every request goes to it; checked first (https only).
            guard let next = API.apiURL(fromAddress: serverAddress) else {
                error = "Enter your organisation's web address, such as cms.example.org. It must be a secure (https) address."
                return false
            }
            // Entries saved for another server are removed only once this sign-in works, and
            // only after the person agreed (4.27.0).
            // Drafts and documents prepared to sign go too (finishSignIn), so they are counted.
            let waiting = api.entriesLostBySigningIn(to: next)
            let differs = next.absoluteString != API.dataServer
            let change = ServerChange(entries: waiting, drafts: differs ? DraftStore.countAllAccounts() : 0,
                                      prepared: differs ? PreparedSignatures.countAllAccounts() : 0,
                                      recordings: differs ? RecordingStore.countAll() : 0,
                                      from: URL(string: UserDefaults.standard.string(forKey: API.dataServerKey) ?? "")?.host ?? API.base.host ?? "the previous server",
                                      to: next, microsoft: microsoft)
            if change.total > 0, confirmedServer != next.absoluteString {
                serverChange = change
                return false
            }
            api.switchServer(to: serverAddress)
        }
        return true
    }

    /// Return in the email or password field on the Mac (4.44.0): as Continue, when Continue
    /// could be chosen; once only (Return may also reach the default button).
    private func submitLogin() {
        guard !busy, !microsoftBusy, !email.isEmpty, !password.isEmpty else { return }
        Task { guard !busy else { return }; await login() }
    }

    /// Return in the code field on the Mac (4.44.0): as Verify and sign in, when it could be chosen.
    private func submitCode() {
        guard !busy, codeDigits.count == 6 else { return }
        Task { guard !busy else { return }; await verify() }
    }

    private func login() async {
        busy = true; error = nil
        api.sessionNotice = nil
        guard useTypedServer(microsoft: false) else { busy = false; return }
        // Said and shown: the person hears which server gets their password.
        announce(asksForServer ? "Signing in to \(API.base.host ?? "your organisation")" : "Signing in")
        do {
            let step: LoginStep = try await api.call("login", body: ["email": email, "password": password])
            apply(step)
            resentNotice = nil
            awaitingCode = true
            // Put VoiceOver (and the keyboard) on the code field — the Continue button that had
            // focus no longer exists — and then say that the screen moved on and what to enter.
            focusCodeField(thenSay: "Password accepted. " + codeInstruction)
        } catch {
            self.error = (asksForServer ? "Signing in to \(API.base.host ?? "your organisation") did not work. Check the address if it is new. " : "") + error.localizedDescription
        }
        busy = false
    }

    /// Repeats the password step with what was typed, which sends a new code and cancels the
    /// earlier one, without going back to the start.
    private func resend() async {
        busy = true; error = nil
        announce("Sending a new code")
        do {
            let step: LoginStep = try await api.call("login", body: ["email": email, "password": password])
            apply(step)
            code = ""
            let notice = emailSent
                ? "A new code was sent. Codes sent earlier no longer work."
                : "The code email could not be sent. Enter the code from your authenticator app."
            resentNotice = notice
            focusCodeField(thenSay: notice)
        } catch {
            self.error = error.localizedDescription
        }
        busy = false
    }

    private func verify() async {
        busy = true; error = nil
        announce("Checking the code")
        do {
            var body: [String: Any] = ["email": email, "code": codeDigits, "device_name": API.deviceName]
            if let loginChallenge, !loginChallenge.isEmpty { body["login_challenge"] = loginChallenge }
            let result: VerifyResult = try await api.call("verify", body: body)
            // The same account after an expired session carries on where it was; otherwise
            // this flips RootView to (fresh) main tabs.
            api.finishSignIn(token: result.token, userId: result.userId, name: result.name)
        } catch {
            self.error = error.localizedDescription
        }
        busy = false
    }

    /// 4.39.0: Sign in with Microsoft. The website's sso.php signs in with Microsoft in the
    /// system sign-in sheet and comes back to this app with a one-time code, redeemed with
    /// sso_exchange and this sign-in's verifier; the token then goes where verify's goes.
    private func signInWithMicrosoft() async {
        // 4.39.0 review (I1): one sign-in at a time (a double tap, or the offline-entries
        // question answered while one is open). Busy first; every early return clears it.
        guard !microsoftBusy, !busy else { return }
        microsoftBusy = true
        error = nil
        api.sessionNotice = nil
        // I5, I6: only for the address the options were read for, and an app id the server takes.
        guard showsMicrosoftButton else { microsoftBusy = false; return }
        guard useTypedServer(microsoft: true) else { microsoftBusy = false; return }
        let appId = MicrosoftSignIn.appId
        guard let verifier = MicrosoftSignIn.makeVerifier(), let state = MicrosoftSignIn.makeState(),
              let start = MicrosoftSignIn.startURL(website: API.base, appId: appId,
                                                   challenge: MicrosoftSignIn.challenge(for: verifier), state: state) else {
            microsoftBusy = false
            showMicrosoftError("Sign in with Microsoft could not start. Try again.")
            return
        }
        pendingVerifier = verifier
        pendingState = state
        // I2: cleared now, so setting it after a cancel is a change VoiceOver follows.
        microsoftButtonFocused = false
        let outcome = await microsoftBrowser.open(start, scheme: appId)
        // One use: whatever came back, this pending sign-in is over. The answer is checked
        // against this call's own state, not what the screen holds now.
        let wasPending = pendingState == state && pendingVerifier == verifier
        pendingVerifier = nil
        pendingState = nil
        switch outcome {
        case .cancelled:
            microsoftCancelled()
        case .failed:
            microsoftBusy = false
            showMicrosoftError("Sign in with Microsoft could not start. Try again.")
        case .returned(let url):
            // I4: not this sign-in's answer, or no code: as if closed.
            guard wasPending, let code = MicrosoftSignIn.callbackCode(url, appId: appId, pendingState: state) else {
                microsoftCancelled()
                return
            }
            announce("Signing in")
            do {
                let result: VerifyResult = try await api.call("sso_exchange", body: [
                    "code": code, "code_verifier": verifier, "device_name": API.deviceName])
                microsoftBusy = false
                // As after verify: the same account after an expired session carries on where
                // it was; otherwise RootView moves to (fresh) main tabs.
                api.finishSignIn(token: result.token, userId: result.userId, name: result.name)
            } catch {
                microsoftBusy = false
                // The server's own reason (for example no account here, or "You chose not to
                // sign in to the app."), or the network message.
                showMicrosoftError(error.localizedDescription)
            }
        }
    }

    /// 4.39.0: the sheet was closed (or gave nothing back): nothing is said; VoiceOver goes
    /// back to the button once the sheet has gone.
    private func microsoftCancelled() {
        microsoftBusy = false
        Task {
            try? await Task.sleep(nanoseconds: 500_000_000)
            microsoftButtonFocused = true
        }
    }

    /// 4.39.0 review (I3): shown once the sheet has gone, so VoiceOver hears it. The banner is
    /// cleared first, so the same message again appears (and is said) again.
    private func showMicrosoftError(_ message: String) {
        error = nil
        Task {
            try? await Task.sleep(nanoseconds: 500_000_000)
            guard !microsoftBusy else { return }
            error = message
        }
    }
}

/// A sign-in field with a visible label above it (a placeholder alone disappears once typing
/// starts and is about 1.7:1) and an outline of 4.5:1 or more against the screen.
private struct SignInField<Field: View>: View {
    let label: String
    @ViewBuilder let field: () -> Field

    var body: some View {
        VStack(alignment: .leading, spacing: 6) {
            // The field carries the same name for VoiceOver, so the visible label is not read twice.
            Text(label)
                .font(.subheadline.weight(.semibold))
                .foregroundStyle(.primary)
                .accessibilityHidden(true)
            field()
                .padding(14)
                .background(Color(.systemBackground), in: RoundedRectangle(cornerRadius: 10))
                .overlay(RoundedRectangle(cornerRadius: 10).stroke(Color.fieldBorder, lineWidth: 1.5))
        }
    }
}

/// A button's text with a spinner beside it while it works: the name never changes, so the
/// focused button is still "Continue" (its value says what is happening).
private struct BusyLabel: View {
    let title: String
    let busy: Bool

    var body: some View {
        HStack(spacing: 8) {
            if busy { ProgressView().accessibilityHidden(true) }
            Text(title)
        }
        .frame(maxWidth: .infinity)
    }
}
